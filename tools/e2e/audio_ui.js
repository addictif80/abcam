// SON des caméras de bout en bout (vrai navigateur, vrai go2rtc, vraies caméras simulées avec un son 440 Hz en PCM A-law comme une Tapo) :
//  - direct en WebRTC, en MSE (WebSocket) et en flux HTTP : bouton haut-parleur, son coupé par défaut, un seul son à la fois, son réellement reçu (mesuré) ;
//  - plein écran ;
//  - relecture : bouton seulement sur les segments enregistrés AVEC son ; le son est réellement décodé.
// Lancer : E2E_AUDIO=1 E2E_SCRIPT=audio_ui.js NVR_GO2RTC_BIN=… NVR_PY=… bash tools/e2e/run.sh   (E2E_AUDIO=1 : les caméras simulées ont un micro)
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const W = process.env.W;
const totp = (login) => execFileSync('php', ['-r', 'require "/home/user/abcam/app/vendor/autoload.php"; echo App\\Support\\Totp::code(trim(file_get_contents($argv[1])));', `${W}/sec_${login}`]).toString();
let failed = 0; const ok = (c, m) => { console.log((c ? 'OK   ' : 'ÉCHEC') + ' ' + m); if (!c) failed++; };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const WS_REFUSED = () => { window.WebSocket = class { constructor() { this.readyState = 0; setTimeout(() => { this.readyState = 3; if (this.onerror) this.onerror(new Event('error')); if (this.onclose) this.onclose(new CloseEvent('close')); }, 80); } send() {} close() {} }; };
const NO_RTC = () => { delete window.RTCPeerConnection; delete window.webkitRTCPeerConnection; };

/** Mesure le son réellement joué par une vidéo : niveau (RMS) d'un flux WebRTC par WebAudio, octets audio décodés pour un flux MSE. */
async function heard(page, sel, ms = 6000) {
  return page.evaluate(async ([s, t]) => {
    const v = document.querySelector(s); if (!v) return { rms: 0, bytes: 0 };
    let rms = 0;
    if (v.srcObject && v.srcObject.getAudioTracks && v.srcObject.getAudioTracks().length) {
      const ac = new AudioContext(); await ac.resume(); const an = ac.createAnalyser(); an.fftSize = 2048; ac.createMediaStreamSource(v.srcObject).connect(an);
      const buf = new Float32Array(an.fftSize); const end = performance.now() + t;
      while (performance.now() < end && rms < 0.01) { await new Promise((r) => setTimeout(r, 200)); an.getFloatTimeDomainData(buf); rms = Math.max(rms, Math.sqrt(buf.reduce((a, x) => a + x * x, 0) / buf.length)); }
      ac.close();
    }
    const end = performance.now() + (rms ? 0 : t); let bytes = v.webkitAudioDecodedByteCount || 0;
    while (!rms && performance.now() < end && bytes === 0) { await new Promise((r) => setTimeout(r, 200)); bytes = v.webkitAudioDecodedByteCount || 0; }
    return { rms, bytes };
  }, [sel, ms]);
}
const muted = (page, sel) => page.evaluate((s) => document.querySelector(s).muted, sel);
const sndVisible = (page, sel) => page.evaluate((s) => { const b = document.querySelector(s); return !!b && !b.hidden; }, sel);
const waitFor = async (fn, ms = 20000) => { const end = Date.now() + ms; while (Date.now() < end) { if (await fn()) return true; await sleep(300); } return false; };
const playing = (page, sel) => page.evaluate((s) => { const v = document.querySelector(s); return !!v && v.videoWidth > 0 && v.currentTime > 0.5; }, sel);

(async () => {
  const browser = await chromium.launch({ channel: 'chromium', args: ['--ignore-certificate-errors', '--autoplay-policy=no-user-gesture-required'] });
  const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1000, height: 900 } });
  const page = await ctx.newPage(); const errors = []; page.on('pageerror', (e) => errors.push(String(e)));
  await page.goto('https://127.0.0.1/connexion'); await page.fill('#login', 'adm'); await page.fill('#password', 'un-mot-de-passe-long'); await page.click('button'); await page.waitForURL('**/connexion/code');
  await page.fill('#code', totp('adm')); await page.click('button'); await page.waitForURL('https://127.0.0.1/');
  const state = await ctx.storageState();                                                                       // la session sert aux autres contextes : pas de nouveau code TOTP

  // ===== 1. Direct en WebRTC =====
  await page.waitForSelector('.tile video');
  ok(await waitFor(() => playing(page, '.tile:nth-child(1) video')), 'WebRTC : image dans la case 1');
  ok(await waitFor(async () => (await page.$$('.tile .snd:not([hidden])')).length === 2), 'WebRTC : un bouton son sur chaque case (les caméras ont du son)');
  ok((await muted(page, '.tile:nth-child(1) video')) && (await muted(page, '.tile:nth-child(2) video')), 'son COUPÉ par défaut sur toutes les cases');
  await page.click('.tile:nth-child(1) .snd');
  ok(!(await muted(page, '.tile:nth-child(1) video')) && (await muted(page, '.tile:nth-child(2) video')) && await page.getAttribute('.tile:nth-child(1) .snd', 'aria-pressed') === 'true', 'bouton case 1 : son activé sur cette case seulement');
  let h = await heard(page, '.tile:nth-child(1) video');
  ok(h.rms > 0.01, 'WebRTC : le son de la caméra arrive réellement (niveau ' + h.rms.toFixed(3) + ')');
  ok(page.url().endsWith('/'), 'cliquer le bouton son n\'ouvre pas le plein écran');
  await page.click('.tile:nth-child(2) .snd');
  ok((await muted(page, '.tile:nth-child(1) video')) && !(await muted(page, '.tile:nth-child(2) video')) && await page.getAttribute('.tile:nth-child(1) .snd', 'aria-pressed') === 'false', 'un seul son à la fois : la case 2 prend le son, la case 1 est recoupée');
  await page.click('.tile:nth-child(2) .snd');
  ok(await muted(page, '.tile:nth-child(2) video'), 'second clic : son coupé');
  // plein écran
  await page.click('.tile:nth-child(1) video', { position: { x: 20, y: 20 } });
  await page.waitForSelector('#full:not([hidden])');
  ok(await waitFor(() => page.evaluate(() => !document.getElementById('fullsnd').hidden)), 'plein écran : bouton son disponible');
  ok(await muted(page, '#fullvideo'), 'plein écran : son coupé par défaut');
  await page.click('#fullsnd');
  ok(!(await muted(page, '#fullvideo')) && await page.getAttribute('#fullsnd', 'aria-pressed') === 'true', 'plein écran : son activé');
  h = await heard(page, '#fullvideo');
  ok(h.rms > 0.01, 'plein écran : le son arrive (niveau ' + h.rms.toFixed(3) + ')');
  await page.click('#fullclose'); await page.waitForSelector('#full', { state: 'hidden' });
  ok(await waitFor(() => playing(page, '.tile:nth-child(1) video')) && await muted(page, '.tile:nth-child(1) video'), 'retour à la grille : son coupé de nouveau');

  // ===== 2. Direct en MSE (WebRTC indisponible) puis en flux HTTP (WebSocket bloquée en plus) =====
  for (const [name, init] of [['MSE (WebSocket)', [NO_RTC]], ['flux HTTP (sans WebSocket)', [WS_REFUSED, NO_RTC]]]) {
    const c2 = await browser.newContext({ ignoreHTTPSErrors: true, storageState: state, viewport: { width: 1000, height: 900 } });
    for (const f of init) await c2.addInitScript(f);
    const p2 = await c2.newPage(); p2.on('pageerror', (e) => errors.push(String(e)));
    await p2.goto('https://127.0.0.1/'); await p2.waitForSelector('.tile video');
    ok(await waitFor(() => playing(p2, '.tile:nth-child(1) video'), 30000), name + ' : image dans la case 1');
    ok(await waitFor(async () => !(await p2.$eval('.tile:nth-child(1) .snd', (b) => b.hidden)), 20000), name + ' : bouton son (le serveur convertit le son en AAC)');
    ok(await muted(p2, '.tile:nth-child(1) video'), name + ' : son coupé par défaut');
    await p2.click('.tile:nth-child(1) .snd');
    h = await heard(p2, '.tile:nth-child(1) video');
    ok(!(await muted(p2, '.tile:nth-child(1) video')) && h.bytes > 0, name + ' : le son est décodé par le navigateur (' + h.bytes + ' octets audio)');
    await c2.close();
  }

  // ===== 3. Relecture : le bouton n'existe que sur les segments enregistrés AVEC son =====
  const post = (url, body) => page.evaluate(([u, b]) => fetch(u, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify(b) }).then((r) => r.status), [url, body]);
  const segs = () => page.evaluate(() => { const to = new Date(Date.now() + 3600000).toISOString(), from = new Date(Date.now() - 3600000).toISOString(); return fetch('/rec/1/range?from=' + from + '&to=' + to).then((r) => r.json()).then((j) => j.segments); });
  ok(await post('/cameras/1/enregistrement', { mode: 'continuous', audio: false }) === 200, 'enregistrement continu SANS son');
  let list = []; for (let i = 0; i < 40 && list.length < 4; i++) { await sleep(1000); list = await segs(); }
  ok(list.length >= 4 && list.every((s) => !s.audio), 'segments enregistrés sans son : ' + list.length);
  const n0 = list.length;
  ok(await post('/cameras/1/enregistrement', { mode: 'continuous', audio: true }) === 200, 'enregistrement continu AVEC son');
  for (let i = 0; i < 60 && !list.slice(n0 + 1).some((s) => s.audio); i++) { await sleep(1000); list = await segs(); }
  const withA = list.filter((s) => s.audio), noA = list.filter((s) => !s.audio);
  ok(withA.length >= 2 && noA.length >= 3, 'segments avec son : ' + withA.length + ', sans son : ' + noA.length);
  await page.goto('https://127.0.0.1/lecture');
  await page.waitForFunction(() => window.NvrPlayback && window.NvrPlayback.state.segs >= 4, null, { timeout: 20000 });
  const visVideo = '.pbvideo:not([hidden])';
  await page.evaluate((t) => window.NvrPlayback.seek(Date.parse(t), true), noA[1].start);
  await page.waitForFunction(() => { const v = document.querySelector('.pbvideo:not([hidden])'); return v && v.videoWidth > 0 && v.currentTime > 0.3; }, null, { timeout: 20000 });
  ok(await waitFor(async () => (await sndVisible(page, '.lane .snd')) === false, 3000), 'relecture d\'un segment SANS son : pas de bouton son');
  ok(await muted(page, visVideo), 'relecture : son coupé par défaut');
  await page.evaluate((t) => window.NvrPlayback.seek(Date.parse(t) + 500, true), withA[withA.length > 2 ? 1 : 0].start);
  await page.waitForFunction(() => { const v = document.querySelector('.pbvideo:not([hidden])'); return v && v.videoWidth > 0 && v.currentTime > 0.3; }, null, { timeout: 20000 });
  ok(await waitFor(() => sndVisible(page, '.lane .snd'), 5000), 'relecture d\'un segment AVEC son : le bouton apparaît');
  await page.click('.lane .snd');
  ok(await waitFor(async () => !(await muted(page, visVideo)), 3000) && await page.getAttribute('.lane .snd', 'aria-pressed') === 'true', 'relecture : son activé');
  h = await heard(page, visVideo, 8000);
  ok(h.bytes > 0, 'relecture : le son enregistré est décodé (' + h.bytes + ' octets audio)');
  await page.click('.lane .snd'); ok(await waitFor(() => muted(page, visVideo), 3000), 'relecture : son recoupé');

  ok(errors.length === 0, 'aucune erreur JavaScript' + (errors.length ? ' : ' + errors.join(' | ') : ''));
  await browser.close(); console.log(failed ? `${failed} échec(s)` : 'Tout est vert'); process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
