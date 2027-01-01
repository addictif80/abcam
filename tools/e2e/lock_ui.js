// Conserver une plage dans la relecture : les événements de la plage sont verrouillés avec elle et apparaissent dans la liste « verrouillés » (vrai navigateur, vrai serveur).
// Lancer : E2E_SCRIPT=lock_ui.js NVR_GO2RTC_BIN=… NVR_PY=… bash tools/e2e/run.sh
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const fs = require('fs');
const W = process.env.W;
const totp = () => execFileSync('php', ['-r', 'require "/home/user/abcam/app/vendor/autoload.php"; echo App\\Support\\Totp::code(trim(file_get_contents($argv[1])));', `${W}/sec_adm`]).toString();
let failed = 0; const ok = (c, m) => { console.log((c ? 'OK   ' : 'ÉCHEC') + ' ' + m); if (!c) failed++; };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const sql = (q) => JSON.parse(execFileSync(process.env.NVR_PY, ['-c', `import sqlite3, json; c = sqlite3.connect("${W}/db.sqlite"); c.row_factory = sqlite3.Row; r = [dict(x) for x in c.execute(${JSON.stringify(q)})]; c.commit(); print(json.dumps(r))`]).toString());
const run = (q) => execFileSync(process.env.NVR_PY, ['-c', `import sqlite3; c = sqlite3.connect("${W}/db.sqlite"); c.execute(${JSON.stringify(q)}); c.commit()`]);
const ts = (ms) => new Date(ms).toISOString().replace('T', ' ').replace('Z', '');
(async () => {
  const now = Date.now() - 20 * 60000;                                                       // il y a 20 minutes : deux événements éloignés l'un de l'autre
  const e1 = now, e2 = now + 15 * 60000;
  run(`INSERT INTO events (camera_id, started_at, ended_at, type, confidence, source, locked) VALUES (1, '${ts(e1)}', '${ts(e1 + 8000)}', 'motion', 70, 'motion', 0)`);
  run(`INSERT INTO events (camera_id, started_at, ended_at, type, confidence, source, locked) VALUES (1, '${ts(e2)}', '${ts(e2 + 8000)}', 'person', 80, 'motion', 0)`);
  const segName = 'rec/cam1/' + new Date(e1 - 30000).toISOString().replace(/[-:]/g, '').replace(/\.\d+Z$/, 'Z') + '.mp4';         // un vrai fichier : sinon la réconciliation disque/base retire la ligne
  fs.mkdirSync(`${W}/vol/rec/cam1`, { recursive: true }); fs.writeFileSync(`${W}/vol/${segName}`, Buffer.alloc(2048, 1));
  run(`INSERT INTO segments (camera_id, start_at, end_at, path, size, has_audio, locked) VALUES (1, '${ts(e1 - 30000)}', '${ts(e1 + 30000)}', '${segName}', 2048, 0, 0)`);
  const browser = await chromium.launch({ channel: 'chromium', args: ['--ignore-certificate-errors'] });
  const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1000, height: 1100 } }); const page = await ctx.newPage();
  const errors = []; page.on('pageerror', (e) => errors.push(String(e)));
  await page.goto('https://127.0.0.1/connexion'); await page.fill('#login', 'adm'); await page.fill('#password', 'un-mot-de-passe-long'); await page.click('button'); await page.waitForURL('**/connexion/code');
  await page.fill('#code', totp()); await page.click('button'); await page.waitForURL('https://127.0.0.1/');

  // 1. liste « verrouillés » vide au départ
  await page.goto('https://127.0.0.1/evenements'); await page.waitForSelector('.evcard');
  ok((await page.$$('.evcard')).length >= 2, 'page Événements : les deux événements sont listés');
  await page.check('#f_lock'); await sleep(1200);
  ok((await page.$$('.evcard')).length === 0, 'filtre « verrouillés » : liste vide au départ');
  // 2. relecture : on se place sur le premier événement et on clique « Conserver » (plage ± 30 s autour de la position)
  await page.goto('https://127.0.0.1/lecture');
  await page.waitForFunction(() => window.NvrPlayback && window.NvrPlayback.state.lanes >= 1, null, { timeout: 15000 });
  await page.evaluate((t) => window.NvrPlayback.seek(t, false), e1 - 3000);                    // comme « Relire » : 3 s avant le début de l'événement
  await sleep(500);
  await page.click('#lock'); await page.waitForFunction(() => /conservée/.test(document.getElementById('actmsg').textContent), null, { timeout: 10000 });
  const msg = await page.textContent('#actmsg');
  ok(/Plage conservée/.test(msg) && /1 événement verrouillé/.test(msg), 'message : « ' + msg + ' »');
  const rows = sql('select id, locked from events order by id');
  ok(rows[0].locked === 1 && rows[1].locked === 0, 'seul l\'événement de la plage est verrouillé : ' + JSON.stringify(rows));
  ok(sql('select locked from segments')[0].locked === 1, 'et la vidéo de la plage aussi');
  // 3. la page Événements : la liste « verrouillés » contient l'événement, avec son cadenas
  await page.goto('https://127.0.0.1/evenements'); await page.waitForSelector('.evcard');
  await page.check('#f_lock'); await page.waitForFunction(() => document.querySelectorAll('.evcard').length === 1, null, { timeout: 8000 });
  ok(await page.$('.evcard .lk') !== null, 'filtre « verrouillés » : l\'événement apparaît, avec 🔒');
  // 4. libérer la plage : l'événement reste verrouillé
  await page.goto('https://127.0.0.1/lecture');
  await page.waitForFunction(() => window.NvrPlayback && window.NvrPlayback.state.lanes >= 1, null, { timeout: 15000 });
  await page.evaluate((t) => window.NvrPlayback.seek(t, false), e1 - 3000); await sleep(500);
  await page.click('#unlock'); await page.waitForFunction(() => /libérée/.test(document.getElementById('actmsg').textContent), null, { timeout: 10000 });
  ok(sql('select locked from events order by id')[0].locked === 1 && sql('select locked from segments')[0].locked === 1, 'plage libérée : l\'événement et la vidéo qu\'il protège restent verrouillés');
  ok(errors.length === 0, 'aucune erreur JavaScript' + (errors.length ? ' : ' + errors.join(' | ') : ''));
  await browser.close(); console.log(failed ? `${failed} échec(s)` : 'Tout est vert'); process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
