// Mises à jour depuis l'admin, en conditions réelles côté panneau ET côté service : le vrai script nvr-update (dépôt Git réel, étiquettes réelles) est lancé comme le ferait nvr-update.path,
// avec une installation et un test de santé SIMULÉS (voir upd_service.py). Vérifie : version proposée, notes (jamais interprétées), demande déposée, progression, succès, puis échec avec retour arrière automatique.
// Lancer : E2E_SCRIPT=updates_ui.js NVR_GO2RTC_BIN=… NVR_PY=… bash tools/e2e/run.sh
const { chromium } = require('playwright');
const { execFileSync, spawn } = require('child_process');
const fs = require('fs');
const W = process.env.W; const D = `${W}/updsvc`;
const totp = () => execFileSync('php', ['-r', 'require "/home/user/abcam/app/vendor/autoload.php"; echo App\\Support\\Totp::code(trim(file_get_contents($argv[1])));', `${W}/sec_adm`]).toString();
let failed = 0; const ok = (c, m) => { console.log((c ? 'OK   ' : 'ÉCHEC') + ' ' + m); if (!c) failed++; };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const svc = (cmd, env) => execFileSync('python3', [`/home/user/abcam/tools/e2e/upd_service.py`, cmd, D], { env: { ...process.env, ...env } });
(async () => {
  fs.mkdirSync(D, { recursive: true }); svc('setup'); svc('check');
  const browser = await chromium.launch({ channel: 'chromium', args: ['--ignore-certificate-errors'] });
  const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1100, height: 1500 } }); const page = await ctx.newPage();
  const errors = []; page.on('pageerror', (e) => errors.push(String(e))); page.on('dialog', (d) => d.accept());
  await page.goto('https://127.0.0.1/connexion'); await page.fill('#login', 'adm'); await page.fill('#password', 'un-mot-de-passe-long'); await page.click('button'); await page.waitForURL('**/connexion/code');
  await page.fill('#code', totp()); await page.click('button'); await page.waitForURL('https://127.0.0.1/');

  await page.goto('https://127.0.0.1/admin/mises-a-jour'); await page.waitForSelector('#upd_avail .card');
  ok(/v0\.1\.0/.test(await page.textContent('#upd_current')), 'version installée affichée : v0.1.0');
  const avail = await page.textContent('#upd_avail');
  ok(/Version v0\.2\.0 disponible/.test(avail) && /le PTZ répond plus vite/.test(avail), 'version v0.2.0 proposée avec ses notes');
  ok(/<b>texte<\/b>/.test(avail) && !(await page.$('#upd_avail b:has-text("texte")')), 'les notes sont du texte brut : le HTML des notes n\'est jamais interprété');

  // demande
  await page.click('button:has-text("Mettre à jour vers v0.2.0")');
  await page.waitForFunction(() => document.querySelector('#upd_run') && !document.querySelector('#upd_run').hidden, null, { timeout: 15000 });
  const req = JSON.parse(fs.readFileSync(`${W}/updreq/request.json`, 'utf8'));
  ok(req.action === 'apply' && req.version === 'v0.2.0' && req.by === 'adm', 'demande déposée pour le service : ' + JSON.stringify({ a: req.action, v: req.version, by: req.by }));
  ok(/attente du service|préparation/.test(await page.textContent('#upd_step')), 'la page indique que la demande attend le service');
  // le service traite la demande (comme nvr-update.path) ; l'installation simulée dure 8 s pour laisser voir la progression
  const proc = spawn('python3', ['/home/user/abcam/tools/e2e/upd_service.py', 'run', D], { env: { ...process.env, NVR_SIM_INSTALL_S: '8' }, stdio: 'ignore' });
  const steps = new Set(); const t0 = Date.now();
  while (Date.now() - t0 < 40000) { const t = await page.textContent('#upd_step').catch(() => ''); if (t) steps.add(t.replace(/^Vers v[\d.]+ — /, '')); if (process.env.E2E_DEBUG) console.log('  t+' + Math.round((Date.now() - t0) / 100) / 10, JSON.stringify(t), fs.existsSync(`${W}/upd/status.json`) ? JSON.stringify((JSON.parse(fs.readFileSync(`${W}/upd/status.json`)).run || {}).step) : ''); if (/terminée/.test(await page.textContent('#upd_banner').catch(() => ''))) break; await sleep(700); }
  ok([...steps].some((s) => /installation/.test(s)), 'progression affichée en direct : ' + JSON.stringify([...steps]).slice(0, 160));
  ok(/Mise à jour v0\.2\.0 terminée/.test(await page.textContent('#upd_banner')), 'bandeau « Mise à jour v0.2.0 terminée »');
  ok(/v0\.2\.0/.test(await page.textContent('#upd_current')) && /à jour/.test(await page.textContent('#upd_avail').catch(() => '')), 'la version installée est maintenant v0.2.0, et « vous êtes à jour »');
  ok(fs.existsSync(`${W}/updreq/request.json`) === false, 'la demande a été consommée');
  const logTail = await page.textContent('#upd_hist'); ok(/v0\.1\.0 → v0\.2\.0/.test(logTail) && /réussie/.test(logTail), 'l\'historique mentionne la mise à jour réussie');
  proc.kill();

  // échec : retour arrière automatique
  svc('publish-bad'); await page.click('button:has-text("Vérifier maintenant")');
  fs.existsSync(`${W}/updreq/request.json`) && ok(JSON.parse(fs.readFileSync(`${W}/updreq/request.json`, 'utf8')).action === 'check', 'demande de vérification déposée');
  svc('run'); await page.waitForSelector('#upd_avail button:has-text("v0.3.0")', { timeout: 30000 });
  ok(true, 'v0.3.0 proposée après la vérification');
  await page.click('button:has-text("Mettre à jour vers v0.3.0")'); await sleep(1500);
  svc('run');
  await page.waitForFunction(() => /retour automatique/.test(document.getElementById('upd_banner').textContent), null, { timeout: 40000 });
  const ban = await page.textContent('#upd_banner'); ok(/v0\.3\.0/.test(ban) && /install\.sh a échoué/.test(ban), 'échec de v0.3.0 : retour automatique annoncé avec la cause : ' + ban.replace(/\s+/g, ' ').slice(0, 130));
  ok(/v0\.2\.0/.test(await page.textContent('#upd_current')), 'la version installée est restée v0.2.0 après le retour arrière');
  const head = execFileSync('git', ['-C', `${D}/src`, 'describe', '--tags', '--exact-match', 'HEAD']).toString().trim(); ok(head === 'v0.2.0', 'le dépôt installé est bien revenu sur v0.2.0 (' + head + ')');
  ok(/annulée/.test(await page.textContent('#upd_hist')), 'l\'historique mentionne l\'annulation');
  ok(errors.length === 0, 'aucune erreur JavaScript' + (errors.length ? ' : ' + errors.join(' | ') : ''));
  await browser.close(); console.log(failed ? `${failed} échec(s)` : 'Tout est vert'); process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
