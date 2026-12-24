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
  const errors = []; const bad = []; page.on('pageerror', (e) => errors.push(String(e))); page.on('response', (r) => { if (r.status() >= 400 && !/\/_s\/ws/.test(r.url())) bad.push(r.status() + ' ' + r.url()); });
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

  // 6b. PTZ : joystick, zoom, positions, repos — toute la chaîne (navigateur → Nginx → Laravel → nvr-core → caméra ONVIF simulée)
  await page.selectOption('#size', '4');
  await page.click('.tile:nth-child(1)');
  await page.waitForSelector('#ptz:not([hidden])', { timeout: 15000 });
  ok(await page.isVisible('#pad') && await page.isVisible('#zoombtns') && await page.isVisible('#presetbox'), 'PTZ : joystick, zoom et positions affichés (capacités lues sur la caméra)');
  ok(!(await page.isVisible('#ptzerr')), 'bandeau d\'erreur PTZ invisible quand il est vide');
  await page.evaluate(() => { document.getElementById('zoombtns').hidden = true; });
  ok(!(await page.isVisible('#zoombtns')), 'un bloc marqué « hidden » est réellement masqué (zoom absent si la caméra n\'en a pas)');
  await page.evaluate(() => { document.getElementById('zoombtns').hidden = false; });
  const state = () => JSON.parse(fs.readFileSync(W + '/onvif_state.json', 'utf8'));
  const pad = await page.locator('#pad').boundingBox();
  const cx = pad.x + pad.width / 2, cy = pad.y + pad.height / 2;
  const s0 = state();
  await page.mouse.move(cx, cy); await page.mouse.down(); await page.mouse.move(cx + pad.width * 0.45, cy - pad.width * 0.2, { steps: 4 });
  await page.waitForTimeout(900);
  await page.mouse.up(); await page.waitForTimeout(800);
  const s1 = state(); const mv = s1.moves.slice(s0.moves.length);
  ok(mv.length >= 1 && mv.at(-1).pan > 0.5 && mv.at(-1).tilt > 0.1, 'joystick vers la droite et le haut : ContinuousMove reçu par la caméra ' + JSON.stringify(mv.at(-1)));
  ok(s1.stops > s0.stops, 'relâcher le joystick envoie un arrêt');
  const z0 = state().moves.length;
  const zb = await page.locator('#zin').boundingBox();
  await page.mouse.move(zb.x + zb.width / 2, zb.y + zb.height / 2); await page.mouse.down(); await page.waitForTimeout(500); await page.mouse.up(); await page.waitForTimeout(600);
  ok(state().moves.slice(z0).some((m) => m.zoom > 0 && m.pan === 0), 'zoom avant maintenu : ContinuousMove zoom reçu');
  await page.click('#psave'); await page.fill('#pname', 'Portail'); await page.click('#pform button');
  await page.waitForSelector('.pitem');
  ok((await page.textContent('.pitem')).includes('Portail'), 'position « Portail » mémorisée et listée');
  await page.waitForSelector('.pitem img', { timeout: 20000 }).catch(() => {});
  ok(await page.$('.pitem img') !== null && await page.evaluate(() => { const i = document.querySelector('.pitem img'); return i && i.complete && i.naturalWidth > 0; }), 'vignette de la position affichée');
  const g0 = state().goto.length;
  await page.click('.pitem img'); await page.waitForTimeout(600);
  ok(state().goto.length === g0 + 1, 'toucher la position envoie GotoPreset à la caméra');
  ok(await page.isVisible('#full') && !(await page.evaluate(() => document.getElementById('full').hidden)), 'la vue plein écran reste ouverte après la saisie');
  await page.click('#pmanage'); await page.click('.pitem button[title="Position de repos"]'); await page.waitForTimeout(500);
  ok((await page.textContent('.pitem')).includes('★'), 'position de repos désignée');
  page.once('dialog', (d) => d.accept());
  await page.click('.pitem button[title="Supprimer"]'); await page.waitForTimeout(800);
  ok(await page.$('.pitem') === null, 'position supprimée');
  // 6c. Patrouille : création par l'interface, exécution RÉELLE par nvr-core (horloge réelle), suspension manuelle puis reprise
  for (const n of ['Entrée porte', 'Allée']) { await page.click('#psave'); await page.fill('#pname', n); await page.click('#pform button'); await page.waitForFunction((x) => [...document.querySelectorAll('.pitem')].some((i) => i.textContent.includes(x)), n); }
  await page.waitForSelector('#patrolbox:not([hidden])');
  await page.click('#patrolbox summary'); await page.fill('#rs_resume', '10'); await page.click('#rs_save'); await page.waitForTimeout(1000);   // reprise après 10 s (les actions précédentes viennent d'être manuelles)
  await page.click('#pnew');
  await page.fill('#pe_name', 'Ronde'); 
  const selects = await page.$$('#pe_steps select'); await selects[1].selectOption({ index: 1 });
  for (const d of await page.$$('#pe_steps input')) await d.fill('3');
  await page.evaluate(() => { document.querySelectorAll('#pe_wins input[type=checkbox]').forEach((c) => { c.checked = true; }); const t = document.querySelectorAll('#pe_wins input[type=time]'); t[0].value = '00:00'; t[1].value = '23:59'; });
  const g00 = state().goto.length;
  await page.click('#pedit button:not([type])');
  await page.waitForSelector('#patrollist .row');
  ok((await page.textContent('#patrollist')).includes('Ronde (2 étapes)'), 'patrouille « Ronde » créée avec 2 étapes');
  const waitFor = async (fn, ms) => { const end = Date.now() + ms; while (Date.now() < end) { if (fn()) return true; await page.waitForTimeout(400); } return false; };
  ok(await waitFor(() => state().goto.length >= g00 + 2, 40000), 'nvr-core exécute la patrouille : au moins 2 positions rejointes automatiquement');
  const seq = state().goto.slice(g00);
  ok(seq.length >= 2 && seq[0] !== seq[1], 'les positions alternent selon les étapes : ' + seq.join(' → '));
  await page.waitForFunction(() => document.getElementById('patrolstate').textContent.includes('En cours'), null, { timeout: 12000 }).catch(() => {});
  ok((await page.textContent('#patrolstate')).includes('En cours'), 'état affiché : ' + (await page.textContent('#patrolstate')));
  // délai de reprise court (10 s) pour l'essai
  await page.fill('#rs_resume', '10'); await page.click('#rs_save'); await page.waitForTimeout(1500);
  const MOVEID = await page.evaluate(() => document.getElementById('fulltitle').textContent);
  await page.evaluate(() => fetch('/ptz/' + document.querySelector('.tile').dataset.id + '/move', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify({ pan: 0.2 }) }));
  await page.waitForTimeout(1500);
  const gBefore = state().goto.length; const t0 = Date.now();
  await page.waitForTimeout(6000);
  console.log('   [diag] gotos pendant la suspension :', JSON.stringify(state().goto.slice(gBefore)), 'caméra ouverte :', MOVEID);
  ok(state().goto.length === gBefore, 'une commande manuelle suspend la patrouille (aucune position pendant 6 s)');
  ok(await waitFor(() => state().goto.length > gBefore, 15000), 'la patrouille reprend après le délai (' + Math.round((Date.now() - t0) / 1000) + ' s après la commande)');
  // désactivation : plus aucun déplacement
  await page.click('#patrollist input[type=checkbox]'); await page.waitForTimeout(2500);
  const gAfter = state().goto.length; await page.waitForTimeout(9000);
  console.log('   [diag] gotos après désactivation :', JSON.stringify(state().goto.slice(gAfter)), '| état :', await page.textContent('#patrolstate'));
  ok(state().goto.length === gAfter, 'patrouille désactivée : plus aucun déplacement');
  page.once('dialog', (d) => d.accept());
  await page.click('#patrollist .row:first-child button:last-child'); await page.waitForTimeout(800);
  ok(await page.$('#patrollist .row') === null, 'patrouille supprimée');
  await page.click('#fullclose');

  // 7. Droits : un « viewer » sans caméra n'obtient aucun flux (même en connaissant l'adresse)
  const ctx2 = await browser.newContext({ ignoreHTTPSErrors: true });
  const p2 = await ctx2.newPage(); await login(p2, 'vue');
  ok((await p2.textContent('body')).includes('Aucune caméra disponible'), 'viewer sans droit : aucune caméra listée');
  const res = await p2.evaluate(() => new Promise((r) => { const s = new WebSocket('wss://' + location.host + '/_s/ws?src=cam1_main'); s.onopen = () => r('ouvert'); s.onerror = () => r('refusé'); setTimeout(() => r('refusé'), 4000); }));
  ok(res === 'refusé', 'viewer : WebSocket directe vers cam1_main ' + res);
  const pr = await p2.evaluate(() => fetch('/ptz/1/move', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: '{"pan":1}' }).then((r) => r.status));
  ok(pr === 403, 'viewer : commande PTZ refusée (403)');
  ok(bad.length === 0, 'aucune requête en erreur (4xx/5xx) pendant le scénario' + (bad.length ? ' : ' + bad.join(' | ') : ''));
  ok(errors.length === 0, 'aucune erreur JavaScript' + (errors.length ? ' : ' + errors.join(' | ') : ''));
  await browser.close();
  console.log(failed ? `\n${failed} échec(s)` : '\nTout est vert');
  process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
