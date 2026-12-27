// Intégrité des enregistrements en conditions réelles : vrais segments, vrais événements (image + clip), journal chaîné et signé, altération détectée.
// Lancer : E2E_SCRIPT=integrity_ui.js NVR_GO2RTC_BIN=… NVR_PY=… bash tools/e2e/run.sh
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const fs = require('fs');
const W = process.env.W;
const totp = () => execFileSync('php', ['-r', 'require "/home/user/abcam/app/vendor/autoload.php"; echo App\\Support\\Totp::code(trim(file_get_contents($argv[1])));', `${W}/sec_adm`]).toString();
let failed = 0; const ok = (c, m) => { console.log((c ? 'OK   ' : 'ÉCHEC') + ' ' + m); if (!c) failed++; };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const py = (code) => execFileSync(process.env.NVR_PY, ['-c', `import sys, json; sys.path.insert(0, "/home/user/abcam/core")\nfrom nvr_core.integrity import Integrity, load_key\nfrom nvr_core.db import Db\ni = Integrity(Db("sqlite:${W}/db.sqlite"), "${W}/vol", load_key("${W}/integrity.key"))\n${code}`]).toString().trim();
(async () => {
  const browser = await chromium.launch({ channel: 'chromium', args: ['--ignore-certificate-errors'] });
  const ctx = await browser.newContext({ ignoreHTTPSErrors: true }); const page = await ctx.newPage();
  await page.goto('https://127.0.0.1/connexion'); await page.fill('#login', 'adm'); await page.fill('#password', 'un-mot-de-passe-long'); await page.click('button'); await page.waitForURL('**/connexion/code');
  await page.fill('#code', totp()); await page.click('button'); await page.waitForURL('https://127.0.0.1/');
  const post = (url, body) => page.evaluate(([u, b]) => fetch(u, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify(b) }).then(async (r) => [r.status, await r.json().catch(() => ({}))]), [url, body]);
  const events = () => page.evaluate(() => fetch('/evenements/liste').then((r) => r.json()).then((j) => j.events));
  await post('/cameras/1/enregistrement', { mode: 'continuous', audio: false });
  await post('/cameras/1/detection', { enabled: true, sensitivity: 6, pre_s: 5, post_s: 6, zones: [], masks: [] });
  let ev = null; for (let t = 0; t < 150000 && !ev; t += 2000) { ev = (await events()).find((e) => e.camera_id === 1 && e.has_clip && e.has_image); if (!ev) await sleep(2000); }
  ok(!!ev, 'un événement réel avec image ET clip existe');
  const kinds = JSON.parse(py('print(json.dumps([r["kind"] for r in i.db.query("SELECT kind FROM integrity_log ORDER BY id")]))'));
  ok(kinds.includes('segment') && kinds.includes('image') && kinds.includes('clip'), 'le journal contient segments, images et clips : ' + JSON.stringify([...new Set(kinds)]) + ' (' + kinds.length + ' lignes)');
  ok(JSON.parse(py('print(json.dumps(i.verify_chain()))')).ok === true, 'la chaîne signée est intacte');
  let v = JSON.parse(py('print(json.dumps(i.verify_files()))'));
  ok(v.mismatched.length === 0 && v.checked > 0, 'tous les fichiers journalisés correspondent à leur empreinte (' + v.checked + ' relus)');
  // altération d'un segment sur le disque
  const seg = JSON.parse(py('print(json.dumps(i.db.query("SELECT path FROM integrity_log WHERE kind=\\"segment\\" ORDER BY id LIMIT 1")[0]["path"]))'));
  const f = `${W}/vol/${seg}`; const buf = fs.readFileSync(f); buf[Math.floor(buf.length / 2)] ^= 0xff; fs.writeFileSync(f, buf);
  v = JSON.parse(py('print(json.dumps(i.verify_files()))'));
  ok(v.mismatched.includes(seg), 'un octet modifié dans ' + seg + ' : détecté');
  fs.unlinkSync(f);
  v = JSON.parse(py('print(json.dumps(i.verify_files()))'));
  ok(v.missing.includes(seg), 'le même fichier supprimé à la main : signalé « disparu sans trace »');
  // la base elle-même : une ligne modifiée casse la chaîne
  py('i.db.execute("UPDATE integrity_log SET sha256 = ? WHERE id = (SELECT MIN(id) FROM integrity_log)", ("0"*64,))');
  const ch = JSON.parse(py('print(json.dumps(i.verify_chain()))'));
  ok(ch.ok === false && /modifiée/.test(ch.reason), 'ligne du journal modifiée dans la base : chaîne rompue (' + ch.reason + ')');
  await browser.close(); console.log(failed ? `${failed} échec(s)` : 'Tout est vert'); process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
