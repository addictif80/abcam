// Écran noir en WebRTC : le média s'établit mais AUCUNE image n'est décodée (cas observé sur un téléphone en Wi-Fi). Le lecteur doit détecter l'absence d'image et basculer seul en MSE.
// On simule le symptôme dans le vrai navigateur : statistiques WebRTC à zéro image et vidéo MediaStream de largeur 0. Lancer : E2E_SCRIPT=webrtc_black.js …
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const W = process.env.W;
const totp = () => execFileSync('php', ['-r', 'require "/home/user/abcam/app/vendor/autoload.php"; echo App\\Support\\Totp::code(trim(file_get_contents($argv[1])));', `${W}/sec_adm`]).toString();
let failed = 0; const ok = (c, m) => { console.log((c ? 'OK   ' : 'ÉCHEC') + ' ' + m); if (!c) failed++; };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
(async () => {
  const browser = await chromium.launch({ channel: 'chromium', args: ['--ignore-certificate-errors', '--autoplay-policy=no-user-gesture-required'] });
  for (const black of [false, true]) {
    if (black) await sleep(30000 - (Date.now() % 30000) + 1500);         // un code TOTP ne sert qu'une fois : fenêtre suivante
    const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1000, height: 700 } });
    if (black) await ctx.addInitScript(() => {
      const real = Object.getOwnPropertyDescriptor(HTMLVideoElement.prototype, 'videoWidth').get;
      Object.defineProperty(HTMLVideoElement.prototype, 'videoWidth', { get() { return this.srcObject instanceof MediaStream ? 0 : real.call(this); } });
      RTCPeerConnection.prototype.getStats = async function () { return new Map([['v', { type: 'inbound-rtp', kind: 'video', framesDecoded: 0, bytesReceived: 12345 }], ['c', { type: 'codec', mimeType: 'video/H265' }]]); };
    });
    const page = await ctx.newPage(); const errors = []; page.on('pageerror', (e) => errors.push(String(e)));
    await page.goto('https://127.0.0.1/connexion'); await page.fill('#login', 'adm'); await page.fill('#password', 'un-mot-de-passe-long'); await page.click('button'); await page.waitForURL('**/connexion/code');
    await page.fill('#code', totp()); await page.click('button'); await page.waitForURL('https://127.0.0.1/');
    const name = black ? 'WebRTC sans image' : 'WebRTC normal';
    await page.waitForSelector('.tile video');
    const st = () => page.$$eval('.tile .badge', (els) => els.map((e) => e.textContent + '|' + e.title));
    if (!black) {
      await page.waitForFunction(() => [...document.querySelectorAll('.tile .badge')].every((e) => /WebRTC|Direct/.test(e.textContent)), null, { timeout: 30000 }).catch(() => {});
      await sleep(8000);
      ok((await page.evaluate(() => [...document.querySelectorAll('.tile video')].every((v) => v.videoWidth > 0))), name + ' : image décodée, aucun repli inutile');
      ok(await page.evaluate(() => [...document.querySelectorAll('.tile video')].every((v) => v.dataset.rtc === 'ok')), name + ' : le contrôle d\'images a validé le flux');
    } else {
      await sleep(15000);
      const badges = await st();
      ok(await page.evaluate(() => [...document.querySelectorAll('.tile video')].every((v) => v.dataset.rtc === 'noframes')), name + ' : absence d\'image détectée après connexion');
      ok(badges.every((b) => /MSE/i.test(b) || /Direct/.test(b)), name + ' : badges ' + JSON.stringify(badges));
      ok(await page.evaluate(() => !window.NvrPlayer.rtcAllowed()), name + ' : WebRTC mis de côté sur cet appareil');
      await page.waitForFunction(() => [...document.querySelectorAll('.tile video')].every((v) => v.srcObject === null || !(v.srcObject instanceof MediaStream)), null, { timeout: 15000 }).catch(() => {});
      ok(await page.evaluate(() => [...document.querySelectorAll('.tile video')].every((v) => v.videoWidth > 0)), name + ' : l\'image apparaît bien en MSE (plus d\'écran noir)');
      await page.click('#diag'); await sleep(500);
      const d = await page.textContent('#diagbox');
      ok(/MSE/i.test(d) && /aucune image décodée/.test(d) && /mis de côté/.test(d), name + ' : le diagnostic explique le repli : ' + d.replace(/\n/g, ' / ').slice(0, 200));
    }
    ok(errors.length === 0, name + ' : aucune erreur JavaScript' + (errors.length ? ' : ' + errors.join(' | ') : ''));
    await ctx.close();
  }
  await browser.close(); console.log(failed ? `${failed} échec(s)` : 'Tout est vert'); process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
