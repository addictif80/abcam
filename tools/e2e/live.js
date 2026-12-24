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

  // 6d. Enregistrement RÉEL (FFmpeg → segments → base) puis relecture dans le navigateur
  {
  const post = (url, body) => page.evaluate(([u, b]) => fetch(u, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify(b) }).then((r) => r.status), [url, body]);
  const rangeNow = () => page.evaluate(() => { const to = new Date(Date.now() + 3600000).toISOString(), from = new Date(Date.now() - 3600000).toISOString(); return fetch('/rec/1/range?from=' + from + '&to=' + to).then((r) => r.json()).then((j) => j.segments); });
  ok(await post('/cameras/1/enregistrement', { mode: 'continuous', audio: false }) === 200, 'enregistrement continu activé sur la caméra 1');
  let segsNow = [];
  for (let i = 0; i < 60 && segsNow.length < 8; i++) { await page.waitForTimeout(1000); segsNow = await rangeNow(); }
  ok(segsNow.length >= 8, 'FFmpeg a écrit et indexé des segments : ' + segsNow.length);
  const contiguous = segsNow.every((s, i) => i === 0 || Math.abs(Date.parse(s.start) - Date.parse(segsNow[i - 1].end)) < 1500);
  ok(contiguous, 'les segments indexés sont contigus');
  await page.goto('https://127.0.0.1/lecture');
  await page.waitForFunction(() => window.NvrPlayback && window.NvrPlayback.state.segs >= 8, null, { timeout: 15000 });
  const vis = () => page.evaluate(() => [...document.querySelectorAll('.pbvideo')].find((v) => !v.hidden));
  const st = () => page.evaluate(() => window.NvrPlayback.state);
  const first = segsNow[1];                                           // on évite le tout premier (plus long : tampon de go2rtc)
  await page.evaluate((t) => window.NvrPlayback.seek(Date.parse(t), true), first.start);
  await page.waitForFunction(() => { const v = [...document.querySelectorAll('.pbvideo')].find((x) => !x.hidden); return v && v.videoWidth === 1280 && v.currentTime > 0.5; }, null, { timeout: 15000 });
  ok(true, 'relecture : image décodée (1280 px) depuis un segment enregistré');
  const s0 = (await st()).activeSeg; const samples = [];
  for (let i = 0; i < 16; i++) { await page.waitForTimeout(500); samples.push((await st()).cur); }
  const mono = samples.every((c, i) => i === 0 || c >= samples[i - 1] - 50);
  const adv = samples.at(-1) - samples[0];
  ok(mono && adv > 5500 && adv < 9000, 'lecture continue à travers plusieurs segments (avancée ' + Math.round(adv) + ' ms en 8 s, sans retour en arrière)');
  ok((await st()).activeSeg !== s0, 'bascule automatique sur le segment suivant (' + s0 + ' → ' + (await st()).activeSeg + ')');
  await page.selectOption('#speed', '2'); await page.waitForTimeout(300);
  ok(await page.evaluate(() => [...document.querySelectorAll('.pbvideo')].some((v) => !v.hidden && v.playbackRate === 2)), 'vitesse ×2 appliquée');
  await page.selectOption('#speed', '1');
  await page.click('#play'); await page.waitForTimeout(500);
  const c0 = (await st()).cur; await page.click('#back10'); await page.waitForTimeout(800);
  const c1 = (await st()).cur;
  ok(c0 - c1 > 8000 && c0 - c1 < 12000, 'bouton −10 s : ' + Math.round((c0 - c1) / 1000) + ' s en arrière');
  await page.click('#fwd10'); await page.waitForTimeout(600);
  ok((await st()).cur - c1 > 8000, 'bouton +10 s');
  await page.click('#play'); await page.waitForTimeout(600);       // pause
  const ct0 = await page.evaluate(() => [...document.querySelectorAll('.pbvideo')].find((v) => !v.hidden).currentTime);
  await page.click('#fnext'); await page.waitForTimeout(500);
  const ct1 = await page.evaluate(() => [...document.querySelectorAll('.pbvideo')].find((v) => !v.hidden).currentTime);
  ok(ct1 > ct0 && ct1 - ct0 < 0.2, 'image par image : +' + ((ct1 - ct0) * 1000).toFixed(0) + ' ms');
  await page.click('#dprev'); await page.waitForTimeout(1200);
  ok((await page.textContent('#cover')).includes('Aucun enregistrement'), 'la veille : aucun enregistrement');
  await page.click('#today'); await page.waitForTimeout(1500);
  ok((await page.textContent('#cover')).includes('min enregistrées'), 'aujourd\'hui : ' + (await page.textContent('#cover')));
  const rng = await page.evaluate((id) => fetch('/rec/seg/' + id, { headers: { Range: 'bytes=0-99' } }).then(async (r) => [r.status, (await r.arrayBuffer()).byteLength, r.headers.get('content-range')]), segsNow[2].id);
  ok(rng[0] === 206 && rng[1] === 100, 'fichier servi par Nginx avec requêtes de plage : ' + JSON.stringify(rng));
  const stat = await page.evaluate(() => fetch('/stockage/etat').then((r) => r.json()));
  ok(stat.volume === true && stat.cameras['1'] && stat.cameras['1'].state === 'recording', 'état du stockage : ' + JSON.stringify(stat.cameras));
  await page.goto('https://127.0.0.1/');
  }

  // 6e. Détection de mouvement RÉELLE → événement (image, vignette, clip) → galerie, lecture, verrouillage, mise en évidence dans le direct
  {
    await page.goto('https://127.0.0.1/');
    await page.waitForSelector('.tile video');
    const st = await page.evaluate(() => fetch('/cameras/1/detection', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify({ enabled: true, sensitivity: 6, pre_s: 5, post_s: 6, zones: [], masks: [] }) }).then((r) => r.status));
    ok(st === 200, 'détection de mouvement activée sur la caméra 1');
    await page.waitForSelector('.tile.hl', { timeout: 90000 }).catch(() => {});
    ok(await page.$('.tile.hl') !== null, 'la case de la caméra est mise en évidence quand un événement est détecté');
    const list = () => page.evaluate(() => fetch('/evenements/liste').then((r) => r.json()).then((j) => j.events));
    let evs = [];
    for (let i = 0; i < 120 && !(evs[0] && evs[0].has_clip && evs[0].end); i++) { await page.waitForTimeout(1500); evs = await list(); }
    ok(evs.length >= 1 && evs[0].has_thumb && evs[0].has_image, 'événement créé avec image et vignette : ' + JSON.stringify(evs[0] && { id: evs[0].id, type: evs[0].type, conf: evs[0].confidence, bbox: evs[0].bbox }));
    ok(!!(evs[0] && evs[0].has_clip && evs[0].end), 'clip assemblé après la fin de l\'événement');
    await page.goto('https://127.0.0.1/evenements');
    await page.waitForSelector('.evcard');
    ok(await page.waitForFunction(() => { const i = document.querySelector('.evcard img'); return i && i.complete && i.naturalWidth === 320; }, null, { timeout: 10000 }).then(() => true).catch(() => false), 'galerie : vignette 320 px affichée');
    await page.selectOption('#f_type', 'person'); await page.waitForTimeout(800);
    ok(await page.$('.evcard') === null, 'filtre par type : aucun événement « personne »');
    await page.selectOption('#f_type', ''); await page.selectOption('#f_cam', '2'); await page.waitForTimeout(800);
    ok(await page.$('.evcard') === null, 'filtre par caméra : aucun événement sur la caméra 2');
    await page.selectOption('#f_cam', '1'); await page.waitForSelector('.evcard[data-id="' + evs[0].id + '"]');
    await page.click('.evcard[data-id="' + evs[0].id + '"]');
    ok(await page.waitForFunction(() => { const i = document.getElementById('evimg'); return i && i.complete && i.naturalWidth === 1280; }, null, { timeout: 10000 }).then(() => true).catch(() => false), 'détail : image pleine résolution (1280 px)');
    const bboxVisible = evs[0].bbox ? await page.isVisible('#evbox') : true;
    ok(bboxVisible, 'cadre de mouvement affiché' + (evs[0].bbox ? '' : ' (aucun cadre fiable : normal)'));
    await page.click('#evclipbtn');
    ok(await page.waitForFunction(() => { const v = document.getElementById('evclip'); return v && !v.hidden && v.videoWidth === 1280 && v.currentTime > 0.5; }, null, { timeout: 15000 }).then(() => true).catch(() => false), 'clip : lu dans le navigateur (non réencodé, 1280 px)');
    const dur = await page.evaluate(() => document.getElementById('evclip').duration);
    const evDur = (Date.parse(evs[0].end) - Date.parse(evs[0].start)) / 1000;
    ok(dur > evDur + 5 && dur < evDur + 5 + 6 + 8, 'durée du clip ' + dur.toFixed(1) + ' s ≈ événement (' + evDur.toFixed(1) + ' s) + 5 s avant + 6 s après');
    await page.click('#evlock'); await page.waitForFunction(() => document.getElementById('evlock').textContent.includes('Déverrouiller'), null, { timeout: 5000 });
    await page.click('#evclose'); await page.check('#f_lock'); await page.waitForTimeout(800);
    ok(await page.$('.evcard .lk') !== null, 'événement verrouillé (🔒) retrouvé avec le filtre « verrouillés »');
    const lockedSegs = await page.evaluate(() => fetch('/rec/1/range?from=' + new Date(Date.now() - 3600000).toISOString() + '&to=' + new Date(Date.now() + 3600000).toISOString()).then((r) => r.json()).then((j) => j.segments.filter((s) => s.locked).length));
    ok(lockedSegs >= 3, 'les segments de la relecture sont verrouillés avec l\'événement : ' + lockedSegs);
    await page.click('.evcard');
    const href = await page.getAttribute('#evreplay', 'href');
    await page.goto('https://127.0.0.1' + href);
    await page.waitForFunction(() => window.NvrPlayback && window.NvrPlayback.state.activeSeg, null, { timeout: 15000 });
    ok(await page.waitForFunction(() => { const v = [...document.querySelectorAll('.pbvideo')].find((x) => !x.hidden); return v && v.videoWidth === 1280 && v.currentTime > 0.3; }, null, { timeout: 15000 }).then(() => true).catch(() => false), '« Relire » ouvre la relecture à l\'instant de l\'événement (image décodée)');
    await page.goto('https://127.0.0.1/');
  }

  // 7. Droits : un « viewer » sans caméra n'obtient aucun flux (même en connaissant l'adresse)
  const ctx2 = await browser.newContext({ ignoreHTTPSErrors: true });
  const p2 = await ctx2.newPage(); await login(p2, 'vue');
  ok((await p2.textContent('body')).includes('Aucune caméra disponible'), 'viewer sans droit : aucune caméra listée');
  const res = await p2.evaluate(() => new Promise((r) => { const s = new WebSocket('wss://' + location.host + '/_s/ws?src=cam1_main'); s.onopen = () => r('ouvert'); s.onerror = () => r('refusé'); setTimeout(() => r('refusé'), 4000); }));
  ok(res === 'refusé', 'viewer : WebSocket directe vers cam1_main ' + res);
  const pr = await p2.evaluate(() => fetch('/ptz/1/move', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: '{"pan":1}' }).then((r) => r.status));
  ok(pr === 403, 'viewer : commande PTZ refusée (403)');
  const sr = await p2.evaluate(() => Promise.all([fetch('/rec/seg/1').then((r) => r.status), fetch('/rec/1/range?from=2026-01-01T00:00:00Z&to=2026-01-02T00:00:00Z').then((r) => r.status)]));
  const er = await p2.evaluate(() => Promise.all([fetch('/evenements/1/image').then((r) => r.status), fetch('/evenements/liste').then((r) => r.json()).then((j) => j.events.length)]));
  ok(er[0] === 403 && er[1] === 0, 'viewer sans droit : image d\'événement refusée et liste vide ' + JSON.stringify(er));
  ok(sr[0] === 403 && sr[1] === 403, 'viewer sans droit : segment et liste refusés (403) ' + JSON.stringify(sr));
  ok(bad.length === 0, 'aucune requête en erreur (4xx/5xx) pendant le scénario' + (bad.length ? ' : ' + bad.join(' | ') : ''));
  ok(errors.length === 0, 'aucune erreur JavaScript' + (errors.length ? ' : ' + errors.join(' | ') : ''));
  await browser.close();
  console.log(failed ? `\n${failed} échec(s)` : '\nTout est vert');
  process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
