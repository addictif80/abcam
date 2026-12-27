// Vue d'ensemble : le marqueur suit le PTZ réel (vrai navigateur, vrai nvr-core, caméra ONVIF simulée dont la position change à chaque commande).
// Lancer : E2E_SCRIPT=site_ui.js NVR_GO2RTC_BIN=… NVR_PY=… bash tools/e2e/run.sh
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const W = process.env.W;
const totp = () => execFileSync('php', ['-r', 'require "/home/user/abcam/app/vendor/autoload.php"; echo App\\Support\\Totp::code(trim(file_get_contents($argv[1])));', `${W}/sec_adm`]).toString();
let failed = 0; const ok = (c, m) => { console.log((c ? 'OK   ' : 'ÉCHEC') + ' ' + m); if (!c) failed++; };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
(async () => {
  const browser = await chromium.launch({ channel: 'chromium', args: ['--ignore-certificate-errors', '--use-gl=angle', '--use-angle=swiftshader', '--enable-unsafe-swiftshader', '--ignore-gpu-blocklist'] });
  const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1280, height: 900 } }); const page = await ctx.newPage(); const errors = []; page.on('pageerror', (e) => errors.push(String(e)));
  await page.goto('https://127.0.0.1/connexion'); await page.fill('#login', 'adm'); await page.fill('#password', 'un-mot-de-passe-long'); await page.click('button'); await page.waitForURL('**/connexion/code');
  await page.fill('#code', totp()); await page.click('button'); await page.waitForURL('https://127.0.0.1/');
  const post = (url, body) => page.evaluate(([u, b]) => fetch(u, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify(b) }).then(async (r) => [r.status, await r.json().catch(() => ({}))]), [url, body]);
  const get = (url) => page.evaluate((u) => fetch(u, { headers: { Accept: 'application/json' } }).then((r) => r.json()), url);
  const yaw = () => page.evaluate(() => Number(document.getElementById('sitecv').dataset.yaw1));
  const waitYaw = async (want, ms = 12000) => { for (let t = 0; t < ms; t += 300) { const y = await yaw(); if (Math.abs(((y - want + 540) % 360) - 180) <= 2) return true; await sleep(300); } return false; };
  const placed = (rot, extra) => post('/vue/cameras/1', { x: 0.2, z: 0.2, rot, ...extra });

  const pos0 = await get('/vue/orientation');
  ok(pos0.positions && pos0.positions['1'] && Math.abs(pos0.positions['1'].pan) < 0.01, 'position PTZ réelle lue auprès de la caméra : ' + JSON.stringify(pos0.positions['1']));
  ok(pos0.positions['2'] !== undefined, 'la deuxième caméra (ONVIF aussi) est lue');
  ok((await placed(90, { pan0: pos0.positions['1'].pan, range: 360 }))[0] === 200, 'placement : orientation 90° pour la position PTZ actuelle (pan 0)');
  await page.goto('https://127.0.0.1/vue'); await page.waitForSelector('#sitecv'); await sleep(2500);
  ok(await waitYaw(90), 'marqueur orienté à 90° (yaw ' + await yaw() + ')');
  ok(/suit le PTZ/.test(await page.textContent('#s_list')), 'la carte indique « L\'orientation suit le PTZ en direct »');

  await post('/ptz/1/move', { pan: 1, tilt: 0, zoom: 0, seconds: 1 }); await post('/ptz/1/stop', {});            // la caméra simulée avance de 0,25 par commande
  const p1 = (await get('/vue/orientation')).positions['1'].pan;
  ok(Math.abs(p1 - 0.25) < 0.02, 'la caméra a pivoté (pan ' + p1 + ')');
  ok(await waitYaw(135), 'le marqueur suit : 90° + 0,25 × 180° = 135° (yaw ' + await yaw() + ')');
  await post('/ptz/1/move', { pan: -1, tilt: 0, zoom: 0, seconds: 1 }); await post('/ptz/1/stop', {}); await post('/ptz/1/move', { pan: -1, tilt: 0, zoom: 0, seconds: 1 }); await post('/ptz/1/stop', {});
  ok(await waitYaw(45), 'retour puis au-delà : pan −0,25 → 45° (yaw ' + await yaw() + ')');

  // Amplitude et sens
  await placed(90, { pan0: 0, range: 180, rev: false });
  await page.goto('https://127.0.0.1/vue'); await sleep(2500);
  ok(await waitYaw(90 + (-0.25) * 90), 'amplitude 180° : −0,25 × 90° → 67,5° (yaw ' + await yaw() + ')');
  await placed(90, { pan0: 0, range: 360, rev: true });
  await page.goto('https://127.0.0.1/vue'); await sleep(2500);
  ok(await waitYaw(90 + 0.25 * 180), 'sens inversé : −0,25 inversé → 135° (yaw ' + await yaw() + ')');

  // Sans référence (placée avant cette fonction) : orientation fixe, jamais inventée
  await page.evaluate(() => 0); const fixed = await page.evaluate(() => fetch('/vue/donnees').then((r) => r.json()).then((j) => j.cameras.find((c) => c.id === 2)));
  ok(fixed.pan0 === null && fixed.placed === false, 'caméra jamais placée : pas de référence, orientation par défaut (fixe)');

  // En mode placement le marqueur ne bouge plus tout seul (on règle l'orientation à la main)
  await page.click('#v_edit'); await sleep(1200); const before = await yaw();
  await post('/ptz/1/move', { pan: 1, tilt: 0, zoom: 0, seconds: 1 }); await post('/ptz/1/stop', {}); await sleep(3500);
  ok(await yaw() === before, 'mode placement : le marqueur reste fixe pendant que la caméra bouge (yaw ' + before + ')');
  await page.screenshot({ path: W + '/site_ptz.png' });
  ok(errors.length === 0, 'aucune erreur JavaScript' + (errors.length ? ' : ' + errors.join(' | ') : ''));
  await browser.close(); console.log(failed ? `${failed} échec(s)` : 'Tout est vert'); process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
