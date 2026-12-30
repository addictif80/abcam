// IA LOCALE de bout en bout : vrai navigateur, vrai nvr-core, VRAI modèle YOLOX (NVR_FACE_MODELS), une caméra qui montre une scène avec des personnes (E2E_FACE_IMAGE, jamais dans le dépôt).
// Écran IA (fournisseur local : aucun avertissement tiers, aucune case à cocher, test du modèle), vrai mouvement → analyse locale → l'événement porte « Détecté : … », 0 octet « envoyé ».
// Lancer : E2E_FACE_IMAGE=/chemin/scene.jpg NVR_FACE_MODELS=/dossier/des/modeles E2E_SCRIPT=ai_local_ui.js NVR_GO2RTC_BIN=… NVR_PY=… bash tools/e2e/run.sh
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const W = process.env.W;
const totp = () => execFileSync('php', ['-r', 'require "/home/user/abcam/app/vendor/autoload.php"; echo App\\Support\\Totp::code(trim(file_get_contents($argv[1])));', `${W}/sec_adm`]).toString();
let failed = 0; const ok = (c, m) => { console.log((c ? 'OK   ' : 'ÉCHEC') + ' ' + m); if (!c) failed++; };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const sql = (q) => JSON.parse(execFileSync(process.env.NVR_PY, ['-c', `import sqlite3, json; c = sqlite3.connect("${W}/db.sqlite"); c.row_factory = sqlite3.Row; print(json.dumps([dict(r) for r in c.execute(${JSON.stringify(q)})]))`]).toString());
(async () => {
  const browser = await chromium.launch({ channel: 'chromium', args: ['--ignore-certificate-errors'] });
  const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1000, height: 1600 } }); const page = await ctx.newPage();
  const errors = []; page.on('pageerror', (e) => errors.push(String(e)));
  await page.goto('https://127.0.0.1/connexion'); await page.fill('#login', 'adm'); await page.fill('#password', 'un-mot-de-passe-long'); await page.click('button'); await page.waitForURL('**/connexion/code');
  await page.fill('#code', totp()); await page.click('button'); await page.waitForURL('https://127.0.0.1/');
  const post = (url, body) => page.evaluate(([u, b]) => fetch(u, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify(b), credentials: 'same-origin' }).then(async (r) => ({ status: r.status, data: await r.json().catch(() => ({})) })), [url, body]);

  // 1. écran : fournisseur local
  await page.goto('https://127.0.0.1/admin/ia');
  ok(await page.isVisible('#warn-1min') && !(await page.isVisible('#info-local')), 'par défaut : le fournisseur tiers (avertissement RGPD visible)');
  await page.selectOption('#a_provider', 'local');
  ok(!(await page.isVisible('#warn-1min')) && await page.isVisible('#info-local') && await page.isVisible('#a_lmodel') && !(await page.isVisible('#a_key')), 'fournisseur local : plus d\'avertissement tiers, plus de clé, choix du modèle');
  await page.selectOption('#a_lmodel', 'yolox_tiny'); await page.fill('#a_quota', '0'); await page.check('#a_enabled');
  await page.click('#a_test'); await page.waitForFunction(() => /chargé|✘/.test(document.getElementById('a_msg').textContent), null, { timeout: 60000 });
  ok(/Modèle local chargé et vérifié \(yolox_tiny \(local\)\).*Rien n'est sorti/.test(await page.textContent('#a_msg')), 'test du modèle local : ' + (await page.textContent('#a_msg')).slice(0, 140));
  await page.click('#a_save'); await page.waitForFunction(() => /enregistrés/.test(document.getElementById('a_msg').textContent), null, { timeout: 15000 });
  ok(true, 'réglages enregistrés sans clé ni modèle de service tiers');
  await page.reload();
  ok(await page.inputValue('#a_provider') === 'local' && await page.inputValue('#a_lmodel') === 'yolox_tiny', 'le choix est conservé après rechargement');
  const card = page.locator('.aicam').first();
  ok(await card.locator('.ai-ack').count() === 0 && /rien n'est envoyé à un tiers/.test(await card.textContent()), 'carte caméra : aucune case de reconnaissance d\'envoi à un tiers');
  await card.locator('.ai-on').check(); await card.locator('.ai-images').selectOption('1'); await card.locator('.ai-gap').fill('5'); await card.locator('.js-save').click();
  await page.waitForFunction(() => /Enregistré/.test(document.querySelector('.aicam .js-save + span, .aicam span[aria-live]')?.textContent || ''), null, { timeout: 15000 }).catch(() => {});
  ok(sql("select ai from cameras where id = 1")[0].ai.includes('"enabled": true') || sql("select ai from cameras where id = 1")[0].ai.includes('"enabled":true'), 'caméra 1 activée en local sans reconnaissance');

  // 2. un vrai mouvement → analyse locale
  await post('/cameras/1/enregistrement', { mode: 'continuous', audio: false });
  await post('/cameras/1/detection', { enabled: true, sensitivity: 8, pre_s: 5, post_s: 6, zones: [], masks: [] });
  let ev = null; for (let t = 0; t < 150000 && !ev; t += 3000) { ev = sql("select * from events where ai_status in ('done','none','failed') order by id limit 1")[0]; if (!ev) await sleep(3000); }
  ok(ev && ev.ai_status === 'done', 'un événement a été analysé : ' + (ev && ev.ai_status));
  ok(ev && ev.ai_model === 'yolox_tiny (local)' && ev.source === 'ai' && ev.type === 'person', 'type « personne », modèle « yolox_tiny (local) » : ' + (ev && ev.type + ' / ' + ev.ai_model));
  ok(ev && /^Détecté : \d+ personnes?\.$/.test(ev.description || ''), 'description fabriquée : ' + (ev && ev.description));
  const lg = sql('select * from ai_log order by id desc limit 1')[0];
  ok(lg && lg.bytes === 0 && lg.model === 'yolox_tiny (local)' && lg.outcome === 'ok', 'journal : 0 octet envoyé, modèle local : ' + JSON.stringify(lg));
  const use = sql('select sum(requests) as r, sum(failed) as f from ai_usage')[0];
  ok(use.r >= 1 && !use.f, 'consommation : ' + use.r + ' analyse(s), aucun échec');

  // 3. l'écran reflète l'usage local
  await page.goto('https://127.0.0.1/admin/ia');
  const body = await page.textContent('body');
  ok(/analysée\(s\) ici/.test(body) && /Journal des analyses/.test(body) && /yolox_tiny \(local\)/.test(body), 'l\'écran parle d\'analyses locales (pas d\'envois) et montre le journal');
  ok(errors.length === 0, 'aucune erreur JavaScript' + (errors.length ? ' : ' + errors.join(' | ') : ''));
  await browser.close(); console.log(failed ? `${failed} échec(s)` : 'Tout est vert'); process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
