// Scénario navigateur : connexion + TOTP, direct WebRTC, repli MSE, grille, plein écran, disposition, droits.
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const fs = require('fs');
const W = process.env.W;
const totp = (login) => execFileSync('php', ['-r', 'require "/home/user/abcam/app/vendor/autoload.php"; echo App\\Support\\Totp::code(trim(file_get_contents($argv[1])));', `${W}/sec_${login}`]).toString();
let failed = 0;
const ok = (c, m) => { console.log((c ? 'OK   ' : 'ÉCHEC') + ' ' + m); if (!c) failed++; };

async function login(page, user) {
  await page.goto('https://127.0.0.1/connexion');
  await page.fill('#login', user); await page.fill('#password', 'un-mot-de-passe-long'); await page.click('button');
  await page.waitForURL('**/connexion/code');
  await page.fill('#code', totp(user)); await page.click('button');
  await page.waitForURL('https://127.0.0.1/');
}
const playing = (page, sel) => page.evaluate((s) => { const v = document.querySelector(s); return v && v.videoWidth > 0 && v.currentTime > 0.5; }, sel);
const waitPlaying = async (page, sel, ms = 20000) => { const end = Date.now() + ms; while (Date.now() < end) { if (await playing(page, sel)) return true; await page.waitForTimeout(300); } return false; };
const badges = (page) => page.$$eval('.tile .badge', (els) => els.map((e) => e.textContent));

(async () => {
  const browser = await chromium.launch({ args: ['--ignore-certificate-errors'] });
  const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 900, height: 900 } });
  const page = await ctx.newPage();
  const errors = []; page.on('pageerror', (e) => errors.push(String(e)));
  if (process.env.E2E_DEBUG) { page.on('websocket', (ws) => { console.log('WS ouvert', ws.url()); ws.on('framesent', (f) => console.log('  >', String(f.payload).slice(0, 80))); ws.on('framereceived', (f) => console.log('  <', String(f.payload).slice(0, 80))); ws.on('close', () => console.log('WS fermé')); }); page.on('console', (m) => console.log('console:', m.type(), m.text())); page.on('response', (r) => { if (r.url().includes('/js/') || r.status() >= 400) console.log('http', r.status(), r.url()); }); }
  await login(page, 'adm');

  // 1. Grille de 4 cases : WebRTC (candidat 127.0.0.1:18555) sur les 2 caméras, flux secondaire
  try { await page.waitForSelector('.tile video', { timeout: 8000 }); } catch (e) {
    console.log('--- DIAGNOSTIC ---\nURL: ' + page.url() + '\nerreurs JS: ' + JSON.stringify(errors) + '\n' + (await page.evaluate(() => document.querySelector('main').innerHTML)).slice(0, 1200));
    await page.screenshot({ path: process.env.W + '/fail.png' }); throw e;
  }
  ok(await waitPlaying(page, '.tile:nth-child(1) video'), 'WebRTC : image décodée dans la case 1 (videoWidth > 0, lecture avancée)');
  ok(await waitPlaying(page, '.tile:nth-child(2) video'), 'WebRTC : image décodée dans la case 2');
  ok((await badges(page)).every((b) => b === 'Direct'), 'états affichés « Direct » : ' + JSON.stringify(await badges(page)));
  const w = await page.evaluate(() => document.querySelector('.tile video').videoWidth);
  ok(w === 640, 'flux secondaire en grille (640 px de large, obtenu : ' + w + ')');

  // 2. Repli MSE : WebRTC « en échec » mémorisé → rechargement → MSE
  await page.evaluate(() => sessionStorage.setItem('nvr.rtcFailUntil', String(Date.now() + 600000)));
  await page.reload();
  ok(await waitPlaying(page, '.tile:nth-child(1) video'), 'MSE : image décodée après repli');
  ok((await badges(page)).every((b) => b === 'Direct (MSE)'), 'états affichés « Direct (MSE) » : ' + JSON.stringify(await badges(page)));

  // 3. Plein écran = flux principal (1280 px)
  await page.click('.tile:nth-child(1)');
  ok(await waitPlaying(page, '#fullvideo'), 'plein écran : image décodée');
  const fw = await page.evaluate(() => document.getElementById('fullvideo').videoWidth);
  ok(fw === 1280, 'plein écran en flux principal (1280 px, obtenu : ' + fw + ')');
  await page.click('#fullclose');
  ok(await page.evaluate(() => document.getElementById('full').hidden), 'plein écran fermé');

  // 4. Réorganiser (toucher deux cases) + enregistrer la disposition + la retrouver après rechargement
  const before = await page.$$eval('.tile', (t) => t.map((x) => x.dataset.id));
  await page.click('#edit'); await page.click('.tile:nth-child(1)'); await page.click('.tile:nth-child(2)');
  const after = await page.$$eval('.tile', (t) => t.map((x) => x.dataset.id));
  ok(after[0] === before[1] && after[1] === before[0], 'permutation de deux cases : ' + before + ' -> ' + after);
  await page.click('#edit');
  page.once('dialog', (d) => d.accept('Salon'));
  await page.click('#save');
  await page.waitForFunction(() => document.querySelector('#layouts').options.length === 2);
  await page.reload();
  const reloaded = await page.$$eval('.tile', (t) => t.map((x) => x.dataset.id));
  ok(reloaded[0] === after[0] && reloaded[1] === after[1], 'disposition « Salon » retrouvée après rechargement');

  // 5. Pagination : 1 case par page
  await page.selectOption('#size', '1');
  ok((await page.textContent('#page')).includes('1 / 2'), 'pagination : ' + (await page.textContent('#page')));
  await page.click('#next');
  ok((await page.textContent('#page')).includes('2 / 2'), 'page suivante');
  ok(await waitPlaying(page, '.tile video'), 'une case : lecture');
  ok(await page.evaluate(() => document.querySelector('.tile video').videoWidth) === 1280, 'une seule case => flux principal');

  // 6. Mise en évidence d'un événement
  await page.evaluate(() => window.NvrLive.highlight(Number(document.querySelector('.tile').dataset.id)));
  ok(await page.$('.tile.hl') !== null, 'case mise en évidence');

  // 7. Droits : un « viewer » sans caméra n'obtient aucun flux (même en connaissant l'adresse)
  const ctx2 = await browser.newContext({ ignoreHTTPSErrors: true });
  const p2 = await ctx2.newPage(); await login(p2, 'vue');
  ok((await p2.textContent('body')).includes('Aucune caméra disponible'), 'viewer sans droit : aucune caméra listée');
  const res = await p2.evaluate(() => new Promise((r) => { const s = new WebSocket('wss://' + location.host + '/_s/ws?src=cam1_main'); s.onopen = () => r('ouvert'); s.onerror = () => r('refusé'); setTimeout(() => r('refusé'), 4000); }));
  ok(res === 'refusé', 'viewer : WebSocket directe vers cam1_main ' + res);
  ok(errors.length === 0, 'aucune erreur JavaScript' + (errors.length ? ' : ' + errors.join(' | ') : ''));
  await browser.close();
  console.log(failed ? `\n${failed} échec(s)` : '\nTout est vert');
  process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
