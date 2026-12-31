// Relecture : vitesses ×0,5 à ×16 (dont ×1,5) et lecture ARRIÈRE (×1 à ×16), dans un vrai navigateur, sur de vrais segments enregistrés par FFmpeg.
// Lancer : E2E_SCRIPT=speed_ui.js NVR_GO2RTC_BIN=… NVR_PY=… bash tools/e2e/run.sh
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const W = process.env.W;
const totp = () => execFileSync('php', ['-r', 'require "/home/user/abcam/app/vendor/autoload.php"; echo App\\Support\\Totp::code(trim(file_get_contents($argv[1])));', `${W}/sec_adm`]).toString();
let failed = 0; const ok = (c, m) => { console.log((c ? 'OK   ' : 'ÉCHEC') + ' ' + m); if (!c) failed++; };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
(async () => {
  const browser = await chromium.launch({ channel: 'chromium', args: ['--ignore-certificate-errors', '--autoplay-policy=no-user-gesture-required'] });
  const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1000, height: 1100 } });
  const page = await ctx.newPage(); const errors = []; page.on('pageerror', (e) => errors.push(String(e)));
  await page.goto('https://127.0.0.1/connexion'); await page.fill('#login', 'adm'); await page.fill('#password', 'un-mot-de-passe-long'); await page.click('button'); await page.waitForURL('**/connexion/code');
  await page.fill('#code', totp()); await page.click('button'); await page.waitForURL('https://127.0.0.1/');
  const post = (url, body) => page.evaluate(([u, b]) => fetch(u, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify(b) }).then((r) => r.status), [url, body]);
  const segs = () => page.evaluate(() => { const to = new Date(Date.now() + 3600000).toISOString(), from = new Date(Date.now() - 3600000).toISOString(); return fetch('/rec/1/range?from=' + from + '&to=' + to).then((r) => r.json()).then((j) => j.segments); });
  ok(await post('/cameras/1/enregistrement', { mode: 'continuous', audio: false }) === 200, 'enregistrement continu activé');
  let list = []; for (let i = 0; i < 70 && list.length < 12; i++) { await sleep(1000); list = await segs(); }
  ok(list.length >= 12, 'segments enregistrés : ' + list.length);
  await page.goto('https://127.0.0.1/lecture');
  await page.waitForFunction(() => window.NvrPlayback && window.NvrPlayback.state.segs >= 12, null, { timeout: 20000 });
  const st = () => page.evaluate(() => window.NvrPlayback.state);
  const vis = () => page.evaluate(() => { const v = document.querySelector('.pbvideo:not([hidden])'); return v ? { w: v.videoWidth, paused: v.paused, t: v.currentTime } : null; });
  const opts = await page.$$eval('#speed option', (o) => o.map((x) => x.value));
  ok(['-16', '-8', '-4', '-2', '-1.5', '-1', '0.5', '1', '1.5', '2', '4', '8', '16'].every((v) => opts.includes(v)), 'vitesses proposées : ' + opts.join(' '));
  const playFrom = async (t, autoplay = true) => { await page.evaluate(([x, a]) => window.NvrPlayback.seek(Date.parse(x), a), [t, autoplay]); };
  const waitVideo = () => page.waitForFunction(() => { const v = document.querySelector('.pbvideo:not([hidden])'); return v && v.videoWidth > 0 && v.readyState >= 2; }, null, { timeout: 20000 });
  const clickPlay = async () => { await page.click('#play'); };

  // 1. ×1,5 vers l'avant : l'horloge avance 1,5 fois plus vite
  await playFrom(list[1].start, true); await waitVideo();
  await page.selectOption('#speed', '1.5'); await sleep(500);
  let a = (await st()).cur; await sleep(4000); let b = (await st()).cur;
  ok(b - a > 4500 && b - a < 8000, '×1,5 : ' + Math.round(b - a) + ' ms d\'enregistrement en 4 s (attendu ≈ 6000)');
  // 2. ×4 vers l'avant
  await page.selectOption('#speed', '4'); await sleep(500);
  a = (await st()).cur; await sleep(2500); b = (await st()).cur;
  ok(b - a > 7000 && b - a < 14000, '×4 : ' + Math.round(b - a) + ' ms en 2,5 s (attendu ≈ 10000)');
  // 3. ARRIÈRE ×2 depuis un segment tardif : l'horloge recule, l'image suit, on traverse un segment
  await page.click('#play');                                                                    // pause
  await page.selectOption('#speed', '-2');
  await playFrom(new Date(Date.parse(list[9].start) + 1500).toISOString(), false); await waitVideo();
  const seg0 = (await st()).activeSeg;
  await clickPlay();                                                                            // lecture arrière
  await sleep(500); const t1 = (await vis()).t; a = (await st()).cur; await sleep(4000); b = (await st()).cur; const v1 = await vis();
  ok(a - b > 5500 && a - b < 11000, 'arrière ×2 : l\'horloge recule de ' + Math.round(a - b) + ' ms en 4 s (attendu ≈ 8000)');
  ok(v1 && v1.paused && v1.w > 0, 'arrière : l\'image est affichée (vidéo en pause, placée à chaque pas)');
  const seg1 = (await st()).activeSeg;
  ok(seg0 !== seg1, 'arrière : le segment précédent est chargé en traversant (' + seg0 + ' → ' + seg1 + ')');
  // 4. ARRIÈRE ×16 jusqu'au début des enregistrements : arrêt propre
  await page.selectOption('#speed', '-16'); await sleep(300);
  let stopped = false; for (let i = 0; i < 30 && !stopped; i++) { await sleep(500); stopped = !(await page.evaluate(() => window.NvrPlayback.state.playing)); }
  ok(stopped, 'arrière ×16 : la lecture s\'arrête au début des enregistrements');
  ok(/Début des enregistrements/.test(await page.textContent('#pbmsg')), 'message : ' + (await page.textContent('#pbmsg')));
  const first = Date.parse(list[0].start);
  ok(Math.abs((await st()).cur - first) < 15000, 'horloge au début des enregistrements (' + Math.round((await st()).cur - first) + ' ms du premier segment)');
  // 5. retour en avant ×1 depuis l'arrière : la lecture normale reprend
  await page.selectOption('#speed', '-1'); await playFrom(list[3].start, false); await waitVideo(); await clickPlay(); await sleep(1500);
  await page.selectOption('#speed', '1'); await sleep(800);
  a = (await st()).cur; await sleep(2500); b = (await st()).cur; const v2 = await vis();
  ok(b - a > 1800 && b - a < 3500 && v2 && !v2.paused, 'retour en avant ×1 : la lecture normale reprend (' + Math.round(b - a) + ' ms en 2,5 s, vidéo en lecture)');
  // 6. sans erreur
  ok(errors.length === 0, 'aucune erreur JavaScript' + (errors.length ? ' : ' + errors.join(' | ') : ''));
  await browser.close(); console.log(failed ? `${failed} échec(s)` : 'Tout est vert'); process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
