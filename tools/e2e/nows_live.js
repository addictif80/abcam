// Réseau qui BLOQUE les WebSocket (logement loué, pare-feu filtrant) : le direct doit s'afficher quand même.
//  A. WebSocket impossible, WebRTC possible  → WebRTC avec signalisation par HTTP POST (/_s/webrtc), image décodée.
//  B. WebSocket impossible, WebRTC impossible → MP4 fragmenté en HTTP progressif (/_s/mp4), image décodée.
//  C. WebSocket qui ne s'ouvre jamais (pare-feu qui jette en silence) → même résultat, après le délai de 5 s.
// Lancer : E2E_SCRIPT=nows_live.js …
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const W = process.env.W;
const totp = () => execFileSync('php', ['-r', 'require "/home/user/abcam/app/vendor/autoload.php"; echo App\\Support\\Totp::code(trim(file_get_contents($argv[1])));', `${W}/sec_adm`]).toString();
let failed = 0; const ok = (c, m) => { console.log((c ? 'OK   ' : 'ÉCHEC') + ' ' + m); if (!c) failed++; };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
// WebSocket factice : échoue comme un pare-feu qui refuse la poignée de main.
const WS_REFUSED = () => { window.WebSocket = class { constructor() { this.readyState = 0; setTimeout(() => { this.readyState = 3; if (this.onerror) this.onerror(new Event('error')); if (this.onclose) this.onclose(new CloseEvent('close')); }, 80); } send() {} close() {} }; };
// WebSocket qui ne répond jamais : ni ouverture, ni erreur (paquets jetés).
const WS_SILENT = () => { window.WebSocket = class { constructor() { this.readyState = 0; } send() {} close() {} }; };
const NO_RTC = () => { delete window.RTCPeerConnection; delete window.webkitRTCPeerConnection; };
(async () => {
  const browser = await chromium.launch({ channel: 'chromium', args: ['--ignore-certificate-errors', '--autoplay-policy=no-user-gesture-required'] });
  const cases = [
    { name: 'A. WebSocket refusée, WebRTC possible', init: [WS_REFUSED], rtc: true, wait: 20000 },
    { name: 'B. WebSocket refusée, sans WebRTC', init: [WS_REFUSED, NO_RTC], rtc: false, wait: 20000 },
    { name: 'C. WebSocket silencieuse (jamais ouverte), sans WebRTC', init: [WS_SILENT, NO_RTC], rtc: false, wait: 30000 },
  ];
  let first = true;
  for (const c of cases) {
    if (!first) await sleep(30000 - (Date.now() % 30000) + 1500);        // un code TOTP ne sert qu'une fois : on attend la fenêtre suivante
    first = false;
    const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1000, height: 700 } });
    for (const f of c.init) await ctx.addInitScript(f);
    const page = await ctx.newPage(); const errors = []; page.on('pageerror', (e) => errors.push(String(e)));
    const reqs = []; page.on('request', (r) => { const u = r.url(); if (/\/_s\//.test(u)) reqs.push(r.method() + ' ' + u.replace(/^https:\/\/[^/]+/, '').replace(/&t=\d+/, '')); });
    await page.goto('https://127.0.0.1/connexion'); await page.fill('#login', 'adm'); await page.fill('#password', 'un-mot-de-passe-long'); await page.click('button'); await page.waitForURL('**/connexion/code');
    await page.fill('#code', totp()); await page.click('button'); await page.waitForURL('https://127.0.0.1/');
    await page.waitForSelector('.tile video');
    const t0 = Date.now();
    await page.waitForFunction(() => { const v = [...document.querySelectorAll('.tile video')]; return v.length > 0 && v.every((e) => e.videoWidth > 0); }, null, { timeout: c.wait }).catch(() => {});
    const secs = ((Date.now() - t0) / 1000).toFixed(1);
    const imaged = await page.evaluate(() => [...document.querySelectorAll('.tile video')].every((v) => v.videoWidth > 0));
    ok(imaged, c.name + ' : l\'image s\'affiche sans WebSocket (après ' + secs + ' s)');
    const badges = await page.$$eval('.tile .badge', (els) => els.map((e) => e.textContent.trim()));
    ok(c.rtc ? badges.every((b) => /WebRTC|Direct/i.test(b)) : badges.every((b) => /MSE|Direct/i.test(b)), c.name + ' : mode affiché ' + JSON.stringify(badges));
    const used = reqs.join(' ');
    ok(c.rtc ? /POST \/_s\/webrtc/.test(used) && !/\/_s\/mp4/.test(used) : /GET \/_s\/mp4/.test(used), c.name + ' : chemin utilisé : ' + [...new Set(reqs.map((r) => r.split('?')[0]))].join(', '));
    ok(await page.evaluate(() => !window.NvrPlayer.wsAllowed()), c.name + ' : WebSocket mise de côté sur cet appareil (10 min)');
    await page.click('#diag'); await sleep(500);
    const d = await page.textContent('#diagbox');
    ok(/WebSocket|HTTP/i.test(d) || c.rtc, c.name + ' : le diagnostic l\'explique : ' + d.replace(/\n/g, ' / ').slice(0, 160));
    // le flux continue d'avancer (pas une image figée)
    const t1 = await page.evaluate(() => document.querySelector('.tile video').currentTime); await sleep(3000);
    const t2 = await page.evaluate(() => document.querySelector('.tile video').currentTime);
    ok(t2 > t1, c.name + ' : la lecture avance (' + t1.toFixed(1) + ' → ' + t2.toFixed(1) + ' s)');
    ok(errors.length === 0, c.name + ' : aucune erreur JavaScript' + (errors.length ? ' : ' + errors.join(' | ') : ''));
    await ctx.close();
  }
  await browser.close(); console.log(failed ? `${failed} échec(s)` : 'Tout est vert'); process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
