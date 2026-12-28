// Copie hors site « à la volée » en conditions réelles : vrai Samba, vrai nvr-core, vrai navigateur. Saisie IP / compte / mot de passe → partages → dossiers → essai → activation
// → les vrais événements partent chiffrés → vérification → altération côté serveur détectée.
// Lancer : E2E_SMB=1 E2E_SCRIPT=offsite_ui.js NVR_GO2RTC_BIN=… NVR_PY=… bash tools/e2e/run.sh
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const fs = require('fs');
const path = require('path');
const W = process.env.W; const SMB_PORT = process.env.SMB_PORT; const SMB_DIR = process.env.SMB_DIR;
const totp = () => execFileSync('php', ['-r', 'require "/home/user/abcam/app/vendor/autoload.php"; echo App\\Support\\Totp::code(trim(file_get_contents($argv[1])));', `${W}/sec_adm`]).toString();
let failed = 0; const ok = (c, m) => { console.log((c ? 'OK   ' : 'ÉCHEC') + ' ' + m); if (!c) failed++; };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const walk = (d) => fs.existsSync(d) ? fs.readdirSync(d, { withFileTypes: true }).flatMap((e) => e.isDirectory() ? walk(path.join(d, e.name)) : [path.join(d, e.name)]) : [];
(async () => {
  const browser = await chromium.launch({ channel: 'chromium', args: ['--ignore-certificate-errors'] });
  const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1100, height: 1400 } }); const page = await ctx.newPage();
  const errors = []; page.on('pageerror', (e) => errors.push(String(e)));
  await page.goto('https://127.0.0.1/connexion'); await page.fill('#login', 'adm'); await page.fill('#password', 'un-mot-de-passe-long'); await page.click('button'); await page.waitForURL('**/connexion/code');
  await page.fill('#code', totp()); await page.click('button'); await page.waitForURL('https://127.0.0.1/');
  const post = (url, body) => page.evaluate(([u, b]) => fetch(u, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify(b) }).then((r) => r.json().then((j) => ({ s: r.status, j }))), [url, body]);
  // de vrais événements avec image et clip, AVANT l'activation (rattrapage) puis après (à la volée)
  await post('/cameras/1/enregistrement', { mode: 'continuous', audio: false });
  await post('/cameras/1/detection', { enabled: true, sensitivity: 6, pre_s: 5, post_s: 6, zones: [], masks: [] });
  const events = () => page.evaluate(() => fetch('/evenements/liste').then((r) => r.json()).then((j) => j.events));
  let ev = null; for (let t = 0; t < 150000 && !ev; t += 2000) { ev = (await events()).find((e) => e.camera_id === 1 && e.has_clip && e.has_image); if (!ev) await sleep(2000); }
  ok(!!ev, 'un événement réel avec image et clip existe avant l\'activation');

  await page.goto('https://127.0.0.1/admin/sauvegarde');
  ok(await page.isVisible('#off_form'), 'page « Sauvegarde hors site » : formulaire de destination');
  await page.fill('#f_host', '127.0.0.1'); await page.fill('#f_port', SMB_PORT); await page.fill('#f_user', 'nvrtest'); await page.fill('#f_password', 'Mauvais-1234');
  await page.click('#f_connect'); await page.waitForFunction(() => /refusé/.test(document.getElementById('f_msg').textContent), null, { timeout: 20000 }).catch(() => {});
  ok(/refusé/.test(await page.textContent('#f_msg')), 'mauvais mot de passe : message clair (« ' + (await page.textContent('#f_msg')) + ' ») et aucun partage affiché');
  ok(await page.isHidden('#f_shares'), 'aucun partage listé après un refus');
  await page.fill('#f_password', 'Test-Passw0rd'); await page.click('#f_connect');
  await page.waitForSelector('#f_share_list button', { timeout: 20000 });
  const shares = await page.$$eval('#f_share_list button', (b) => b.map((x) => x.textContent));
  ok(shares.some((s) => s.includes('sauvegardes')) && shares.some((s) => s.includes('autre')) && !shares.some((s) => /prive|IPC/.test(s)), 'partages listés automatiquement, sans les partages spéciaux ou masqués : ' + JSON.stringify(shares));
  await page.click('#f_share_list button:has-text("sauvegardes")'); await page.waitForSelector('#f_browse:not([hidden])');
  await page.fill('#f_newdir', 'NVR-Maison'); await page.click('#f_mk'); await page.waitForFunction(() => /NVR-Maison/.test(document.getElementById('f_dest').textContent), null, { timeout: 15000 });
  ok(/\\sauvegardes\\NVR-Maison$/.test(await page.textContent('#f_dest')), 'dossier créé et choisi : ' + (await page.textContent('#f_dest')));
  ok(await page.isDisabled('#f_save'), '« Enregistrer » reste inactif tant que l\'écriture n\'a pas été testée');
  await page.click('#f_test'); await page.waitForFunction(() => /✔/.test(document.getElementById('f_result').textContent), null, { timeout: 20000 });
  ok(await page.isEnabled('#f_save'), 'essai d\'écriture, relecture et suppression réussi : l\'enregistrement devient possible');
  await page.click('#f_save'); await page.waitForSelector('#off_key:not([hidden])', { timeout: 20000 });
  const key = await page.textContent('#off_keyval');
  ok(/^NVRK-/.test(key), 'la clé de chiffrement est affichée une seule fois : ' + key.slice(0, 9) + '…');
  ok(await page.isDisabled('#off_keyhide'), 'la clé ne peut être masquée qu\'après confirmation de sa conservation');
  await page.check('#off_keyok'); await page.click('#off_keyhide'); await page.waitForLoadState('load'); await sleep(1500);
  const html = await page.content();
  ok(!html.includes('Test-Passw0rd') && !html.includes(key), 'ni le mot de passe ni la clé ne figurent dans la page rechargée');

  // le rattrapage + les nouveaux événements partent, chiffrés
  const share = `${SMB_DIR}/share1/NVR-Maison`;
  let enc = []; for (let t = 0; t < 90000; t += 2000) { enc = walk(share).filter((f) => f.endsWith('.enc')); if (enc.length >= 3) break; await sleep(2000); }
  ok(enc.length >= 3, enc.length + ' fichier(s) chiffré(s) présents sur le partage');
  const clip = enc.find((f) => f.endsWith('.mp4.enc') && f.includes('/ev/'));
  const raw = clip ? fs.readFileSync(clip) : Buffer.alloc(0);
  ok(clip && raw.slice(0, 6).toString() === 'NVRE1\n' && !raw.includes(Buffer.from('ftyp')), 'le clip stocké sur le NAS est illisible (en-tête NVRE1, aucune structure MP4 visible)');
  await page.goto('https://127.0.0.1/admin/sauvegarde'); await page.waitForSelector('#off_status .kpi', { timeout: 20000 });
  await page.waitForFunction(() => /connectée/.test(document.getElementById('off_status').textContent), null, { timeout: 30000 }).catch(() => {});
  const txt = await page.textContent('#off_status');
  ok(/connectée/.test(txt) && /Envoyés/.test(txt), 'état affiché : destination connectée et compteurs');
  // vérification : tout est présent et relu
  await page.click('button:has-text("Vérifier la copie maintenant")');
  await page.waitForFunction(() => /relus/.test(document.getElementById('off_status').textContent), null, { timeout: 40000 }).catch(() => {});
  ok(/présents, \d+ relus/.test(await page.textContent('#off_status')), 'vérification : présence et relecture déchiffrée réussies');
  // altération côté serveur distant
  const b = Buffer.from(raw); b[Math.floor(b.length / 2)] ^= 0xff; fs.writeFileSync(clip, b);
  await page.click('button:has-text("Vérifier la copie maintenant")');
  await page.waitForFunction(() => /altéré|échec/.test(document.getElementById('off_status').textContent + document.getElementById('off_alerts').textContent), null, { timeout: 60000 }).catch(() => {});
  const after = (await page.textContent('#off_alerts')) + (await page.textContent('#off_status'));
  ok(/altéré|échec/.test(after), 'un octet modifié sur le NAS : détecté et signalé (' + (/vérification de la copie en échec[^.]*/.exec(after) || [''])[0].slice(0, 80) + ')');
  ok(errors.length === 0, 'aucune erreur JavaScript' + (errors.length ? ' : ' + errors.join(' | ') : ''));
  await browser.close(); console.log(failed ? `${failed} échec(s)` : 'Tout est vert'); process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
