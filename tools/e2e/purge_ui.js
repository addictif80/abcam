// Purge totale en conditions réelles : vrais segments enregistrés, vrai nvr-core, vrai navigateur.
// Lancer : NVR_PURGE_GRACE_S=5 E2E_SCRIPT=purge_ui.js NVR_GO2RTC_BIN=… NVR_PY=… bash tools/e2e/run.sh
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const fs = require('fs');
const W = process.env.W;
const totp = () => execFileSync('php', ['-r', 'require "/home/user/abcam/app/vendor/autoload.php"; echo App\\Support\\Totp::code(trim(file_get_contents($argv[1])));', `${W}/sec_adm`]).toString();
let failed = 0; const ok = (c, m) => { console.log((c ? 'OK   ' : 'ÉCHEC') + ' ' + m); if (!c) failed++; };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const segs = () => (fs.existsSync(`${W}/vol/rec/cam1`) ? fs.readdirSync(`${W}/vol/rec/cam1`).filter((f) => f.endsWith('.mp4')).sort() : []);
const iso = (name) => name.replace(/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})Z\.mp4$/, '$1-$2-$3T$4:$5:$6Z');
(async () => {
  const browser = await chromium.launch({ channel: 'chromium', args: ['--ignore-certificate-errors'] });
  const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1100, height: 1600 } }); const page = await ctx.newPage();
  const errors = []; page.on('pageerror', (e) => errors.push(String(e)));
  await page.goto('https://127.0.0.1/connexion'); await page.fill('#login', 'adm'); await page.fill('#password', 'un-mot-de-passe-long'); await page.click('button'); await page.waitForURL('**/connexion/code');
  await page.fill('#code', totp()); await page.click('button'); await page.waitForURL('https://127.0.0.1/');
  const post = (url, body) => page.evaluate(([u, b]) => fetch(u, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify(b) }).then((r) => r.json().then((j) => ({ s: r.status, j }))), [url, body]);
  await post('/cameras/1/enregistrement', { mode: 'continuous', audio: false });
  let list = []; for (let t = 0; t < 90000; t += 2000) { list = segs(); if (list.length >= 5) break; await sleep(2000); }
  ok(list.length >= 5, list.length + ' segments enregistrés sur le disque');
  await sleep(8000);                                                                                                  // les premiers sont désormais plus vieux que le délai de grâce (5 s)
  list = segs(); const locked = list[1];
  const lk = await post('/rec/1/verrou', { from: iso(locked), to: iso(locked).replace(/:(\d{2})Z$/, (m, s) => ':' + String(Math.min(59, Number(s) + 1)).padStart(2, '0') + 'Z'), locked: true });
  ok(lk.s === 200, 'un segment est verrouillé : ' + locked);

  await page.goto('https://127.0.0.1/cameras'); await page.waitForSelector('#purgebox');
  ok(await page.isDisabled('#purge_go'), 'bouton inactif tant que la confirmation n\'est pas saisie');
  await page.fill('#purge_confirm', 'purger'); ok(await page.isDisabled('#purge_go'), 'minuscules refusées : bouton inactif');
  await page.check('#purge_locked'); ok(/PURGER TOUT/.test(await page.textContent('#purge_need')), 'case « verrouillés » : la phrase demandée devient « PURGER TOUT »');
  await page.fill('#purge_confirm', 'PURGER'); ok(await page.isDisabled('#purge_go'), '« PURGER » ne suffit pas quand les verrouillés sont inclus');
  await page.uncheck('#purge_locked'); await page.fill('#purge_confirm', 'PURGER'); ok(await page.isEnabled('#purge_go'), 'confirmation exacte : bouton actif');
  const before = segs();
  page.on('dialog', (d) => d.accept());
  await page.click('#purge_go');
  await page.waitForFunction(() => /Terminé/.test(document.getElementById('purge_msg').textContent), null, { timeout: 60000 });
  const msg = await page.textContent('#purge_msg'); ok(/\d+ enregistrement/.test(msg), 'message de fin : ' + msg.slice(0, 110));
  const after = segs();
  ok(before.filter((f) => f !== locked && f < before[before.length - 3]).every((f) => !after.includes(f)), 'les anciens segments non verrouillés ont disparu du disque');
  ok(after.includes(locked), 'le segment VERROUILLÉ est conservé');
  const kept = before.slice(-1)[0]; ok(after.includes(kept) || after.some((f) => f > before[before.length - 1]), 'les segments récents ne sont pas touchés (enregistrement en cours)');
  const rows = JSON.parse(execFileSync(process.env.NVR_PY, ['-c', `import sys, json, sqlite3; c = sqlite3.connect("${W}/db.sqlite"); print(json.dumps([r[0] for r in c.execute("select path from segments where locked = 1")]))`]).toString());
  ok(rows.some((p) => p.endsWith(locked)), 'la base conserve la ligne du segment verrouillé');

  // inclure les verrouillés
  await page.check('#purge_locked'); await page.fill('#purge_confirm', 'PURGER TOUT'); await page.click('#purge_go');
  await page.waitForFunction(() => /Terminé/.test(document.getElementById('purge_msg').textContent) && !/\b0 enregistrement\(s\) et 0/.test(document.getElementById('purge_msg').textContent), null, { timeout: 60000 }).catch(() => {});
  await sleep(1500);
  ok(!segs().includes(locked), 'avec « inclure les verrouillés » : le segment verrouillé est supprimé aussi');
  const audit = execFileSync(process.env.NVR_PY, ['-c', `import sqlite3; c = sqlite3.connect("${W}/db.sqlite"); print([r[0] for r in c.execute("select detail from audit_log where action='purge_all' order by id")])`]).toString();
  ok(/sans les éléments verrouillés/.test(audit) && /avec les éléments verrouillés/.test(audit), 'les deux purges sont inscrites au journal d\'audit : ' + audit.trim());
  ok(errors.length === 0, 'aucune erreur JavaScript' + (errors.length ? ' : ' + errors.join(' | ') : ''));
  await browser.close(); console.log(failed ? `${failed} échec(s)` : 'Tout est vert'); process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
