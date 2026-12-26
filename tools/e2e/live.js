// Scénario navigateur : connexion + TOTP, direct WebRTC, repli MSE, grille, plein écran, disposition, droits.
const { chromium, devices } = require('playwright');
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
  const errors = []; const bad = []; page.on('pageerror', (e) => errors.push(String(e))); page.on('response', (r) => { if (r.status() >= 400 && !/\/_s\/ws/.test(r.url()) && !(r.status() === 422 && /\/cameras\/2\/enregistrement/.test(r.url()))) bad.push(r.status() + ' ' + r.url()); });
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

  // 6f. Chronologie complète : zoom, marqueurs d'événements, aperçus, saut d'événement, « événements seulement », signet, instantané, export, conservation, 2 caméras synchronisées
  {
    const csrfPost = (url, body) => page.evaluate(([u, b]) => fetch(u, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify(b) }).then((r) => r.status), [url, body]);
    ok(await csrfPost('/cameras/2/enregistrement', { mode: 'continuous', audio: false }) === 200, 'enregistrement continu activé sur la caméra 2');
    const segCount = (cam) => page.evaluate((c) => fetch('/rec/' + c + '/range?from=' + new Date(Date.now() - 3600000).toISOString() + '&to=' + new Date(Date.now() + 3600000).toISOString()).then((r) => r.json()).then((j) => j.segments.length), cam);
    for (let i = 0; i < 70 && (await segCount(2)) < 4; i++) await page.waitForTimeout(1000);
    ok((await segCount(2)) >= 4, 'la caméra 2 enregistre aussi : ' + (await segCount(2)) + ' segments');
    await page.goto('https://127.0.0.1/lecture?camera=1');
    await page.waitForFunction(() => window.NvrPlayback && window.NvrPlayback.state.ready && window.NvrPlayback.state.segs >= 8 && window.NvrPlayback.state.events >= 1, null, { timeout: 20000 });
    const S = () => page.evaluate(() => window.NvrPlayback.state);
    const ev0 = (await page.evaluate(() => window.NvrPlayback.eventsList()))[0];
    // zoom de la minute au jour
    ok(await page.textContent('#zlabel') === 'Jour', 'chronologie : niveau initial « Jour »');
    const labels = [];
    for (let i = 0; i < 5; i++) { await page.click('#zin'); labels.push(await page.textContent('#zlabel')); }
    ok(labels.join(',') === '6 h,1 h,15 min,5 min,1 min' && await page.isDisabled('#zin'), 'zoom du jour à la minute : ' + labels.join(' → '));
    for (let i = 0; i < 5; i++) await page.click('#zout');
    ok(await page.textContent('#zlabel') === 'Jour' && await page.isDisabled('#zout'), 'dézoom jusqu\'au jour');
    // marqueur d'événement lisible une fois dézoomé : un appui dessus sélectionne l'événement et lance la relecture avant le début
    const pt = await page.evaluate((t) => window.NvrPlayback.pointOf(t + 1000, 0), ev0.start);
    const orange = await page.evaluate(([x, y]) => { const c = document.getElementById('tl'), r = c.getBoundingClientRect(), d = window.devicePixelRatio || 1, ctx = c.getContext('2d'); let n = 0;
      for (let dx = -25; dx <= 25; dx++) { const px = ctx.getImageData(Math.round((x + dx - r.left) * d), Math.round((y - r.top) * d), 1, 1).data; if (px[0] > 200 && px[1] > 130 && px[1] < 190 && px[2] < 90) n++; } return n; }, [pt.x, pt.y]);
    ok(orange >= 3, 'marqueur d\'événement orange (« mouvement ») visible au zoom « Jour » (' + orange + ' pixels orange sur la ligne)');
    await page.mouse.click(pt.x, pt.y);
    await page.waitForSelector('#evsel:not([hidden])', { timeout: 5000 });
    ok(Math.abs((await S()).cur - (ev0.start - 3000)) < 4000 && (await page.textContent('#evseltxt')).includes('Mouvement'), 'appui sur le marqueur : événement sélectionné, lecture 3 s avant');
    ok(await page.waitForFunction(() => { const v = [...document.querySelectorAll('.pbvideo')].find((x) => !x.hidden); return v && v.videoWidth === 1280 && v.currentTime > 0.2; }, null, { timeout: 15000 }).then(() => true).catch(() => false), 'lecture de l\'événement (image décodée)');
    // aperçu au survol : vignette de l'événement, puis image de l'enregistrement hors événement
    await page.mouse.move(pt.x - 3, pt.y); await page.mouse.move(pt.x, pt.y);
    ok(await page.waitForFunction(() => { const p = document.getElementById('tlpop'), i = document.getElementById('tlpopimg'); return !p.hidden && i.complete && i.naturalWidth > 0 && i.src.includes('/vignette'); }, null, { timeout: 8000 }).then(() => true).catch(() => false), 'survol d\'un événement : vignette affichée');
    const quiet = await page.evaluate(() => { const l = window.NvrPlayback; const e = l.eventsList(); return null; });
    const segs0 = await page.evaluate(() => fetch('/rec/1/range?from=' + new Date(Date.now() - 3600000).toISOString() + '&to=' + new Date(Date.now() + 3600000).toISOString()).then((r) => r.json()).then((j) => j.segments));
    const evs1 = await page.evaluate(() => window.NvrPlayback.eventsList());
    const free = segs0.map((s) => Date.parse(s.start) + 20000).find((t) => evs1.every((e) => t < e.start - 8000 || t > e.end + 8000));
    if (free) {
      for (let i = 0; i < 3; i++) await page.click('#zin');                    // 15 min : 1 px ≈ 1 s, le pointage d'un marqueur ne déborde plus
      const q = await page.evaluate((t) => window.NvrPlayback.pointOf(t, 0), free);
      const probeUrl = await page.evaluate((t) => fetch('/rec/1/frame?t=' + encodeURIComponent(new Date(Math.floor(t / 5000) * 5000).toISOString()) + '&w=160').then(async (r) => [r.status, r.headers.get('content-type'), (await r.arrayBuffer()).byteLength]), free);
      console.log('   diagnostic /rec/1/frame :', JSON.stringify(probeUrl), '| ev/tl :', fs.existsSync(W + '/vol/ev/tl/cam1') ? fs.readdirSync(W + '/vol/ev/tl/cam1').join(',') : 'absent');
      await page.mouse.move(q.x + 40, q.y); await page.mouse.move(q.x, q.y);
      ok(await page.waitForFunction(() => { const i = document.getElementById('tlpopimg'); return !document.getElementById('tlpop').hidden && i.complete && i.naturalWidth === 160 && i.src.includes('/frame?'); }, null, { timeout: 10000 }).then(() => true).catch(() => false), 'survol de la chronologie : image de l\'enregistrement à cet instant (160 px, générée à la demande)');
      await page.mouse.move(5, 5);
      for (let i = 0; i < 3; i++) await page.click('#zout');
    } else ok(true, 'survol hors événement : non testé (événements trop rapprochés)');
    await page.mouse.move(5, 5);
    // filtre par type, saut d'événement en événement
    await page.click('#typefilter [data-type=motion]');
    ok((await S()).events === 0, 'filtre par type : « mouvement » masqué, plus aucun événement visible');
    await page.click('#evnext'); ok((await page.textContent('#pbmsg')).includes('Aucun événement'), 'saut sans événement visible : message clair');
    await page.click('#typefilter [data-type=motion]');
    ok((await S()).events >= 1, 'filtre par type : « mouvement » de nouveau affiché');
    await page.evaluate((t) => window.NvrPlayback.seek(t, false), segs0[1] ? Date.parse(segs0[1].start) : ev0.start - 60000);
    await page.click('#evnext'); await page.waitForTimeout(600);
    ok(Math.abs((await S()).cur - (evs1.find((e) => e.start > Date.parse(segs0[1].start) + 3500).start - 3000)) < 4000, 'bouton « Événement › » : saut au prochain événement');
    await page.click('#play'); await page.waitForTimeout(300);                 // pause : le curseur ne bouge plus tout seul
    const afterNext = (await S()).cur;
    await page.click('#evprev'); await page.waitForTimeout(600);
    ok((await S()).cur < afterNext - 1000 || (await page.textContent('#pbmsg')).includes('Aucun événement plus ancien'), 'bouton « ‹ Événement » : saut vers un événement plus ancien, ou message s\'il n\'y en a pas');
    // mode « événements seulement » : hors événement, la lecture saute directement au prochain
    await page.evaluate((t) => window.NvrPlayback.seek(t, true), Date.parse(segs0[1].start) + 1000);
    await page.check('#evonly'); await page.waitForTimeout(1500);
    const inEv = await page.evaluate(() => { const s = window.NvrPlayback.state, ev = window.NvrPlayback.eventsList(); return ev.some((e) => s.cur >= e.start - 3500 && s.cur <= e.end + 6500); });
    ok(inEv, 'mode « événements seulement » : la lecture est placée dans un événement');
    await page.uncheck('#evonly'); await page.click('#play'); await page.waitForTimeout(300);
    // signet
    const mk0 = (await S()).marks;
    await page.fill('#bmlabel', 'Livraison colis'); await page.click('#bmadd');
    await page.waitForFunction((n) => window.NvrPlayback.state.marks === n + 1, mk0, { timeout: 8000 });
    ok(await page.isVisible('#bmlist [data-bm]') && (await page.textContent('#bmlist')).includes('Livraison colis'), 'signet ajouté, listé avec son nom');
    await page.click('#bmlist [data-del]'); await page.waitForFunction((n) => window.NvrPlayback.state.marks === n, mk0, { timeout: 8000 });
    ok(true, 'signet supprimé');
    // instantané
    await page.evaluate((t) => window.NvrPlayback.seek(t, false), Date.parse(segs0[2].start) + 5000);
    const [dl] = await Promise.all([page.waitForEvent('download', { timeout: 20000 }), page.click('#snap')]);
    const snapPath = await dl.path(); const snapBytes = fs.readFileSync(snapPath);
    ok(snapBytes.length > 5000 && snapBytes[0] === 0xff && snapBytes[1] === 0xd8 && /^instantane-/.test(dl.suggestedFilename()), 'instantané : JPEG de ' + snapBytes.length + ' octets (' + dl.suggestedFilename() + ')');
    // export d'une plage début / fin
    const a = Date.parse(segs0[2].start) + 2000;
    await page.evaluate((t) => window.NvrPlayback.seek(t, false), a); await page.click('#markin');
    await page.evaluate((t) => window.NvrPlayback.seek(t, false), a + 20000); await page.click('#markout');
    ok((await page.textContent('#marktxt')).includes('→'), 'plage début → fin choisie');
    await page.click('#export');
    await page.waitForSelector('#actmsg a', { timeout: 40000 });
    const href = await page.getAttribute('#actmsg a', 'href');
    const exp = await page.evaluate((h) => fetch(h).then(async (r) => [r.status, r.headers.get('content-type'), r.headers.get('content-disposition'), Array.from(new Uint8Array(await r.arrayBuffer()))]), href);
    fs.writeFileSync(W + '/export.mp4', Buffer.from(exp[3]));
    const dur = parseFloat(execFileSync('ffprobe', ['-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', W + '/export.mp4']).toString());
    ok(exp[0] === 200 && exp[1] === 'video/mp4' && /attachment/.test(exp[2]) && dur > 18 && dur < 26, 'export : MP4 de ' + dur.toFixed(1) + ' s pour 20 s demandées (' + exp[3].length + ' octets)');
    // conservation de la plage
    const locked = () => page.evaluate(() => fetch('/rec/1/range?from=' + new Date(Date.now() - 3600000).toISOString() + '&to=' + new Date(Date.now() + 3600000).toISOString()).then((r) => r.json()).then((j) => j.segments.filter((s) => s.locked).length));
    await page.evaluate(() => fetch('/evenements/liste?locked=1').then((r) => r.json()).then((j) => Promise.all(j.events.map((e) => fetch('/evenements/' + e.id + '/verrou', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify({ locked: false }) })))));
    const fresh = await page.evaluate(() => fetch('/rec/1/range?from=' + new Date(Date.now() - 3600000).toISOString() + '&to=' + new Date(Date.now() + 3600000).toISOString()).then((r) => r.json()).then((j) => j.segments.filter((s) => !s.locked)));
    const target = fresh[fresh.length - 3];
    await page.click('#markclear');
    await page.evaluate((t) => window.NvrPlayback.seek(t, false), Date.parse(target.start) + 5000); await page.click('#markin');
    await page.evaluate((t) => window.NvrPlayback.seek(t, false), Date.parse(target.start) + 25000); await page.click('#markout');
    const l0 = await locked(); await page.click('#lock'); await page.waitForTimeout(1200); const l1 = await locked();
    ok(l1 > l0, 'conservation de la plage : segments verrouillés ' + l0 + ' → ' + l1);
    await page.click('#unlock'); await page.waitForTimeout(1200);
    if (await locked() !== l0) console.log('   diagnostic verrous :', JSON.stringify(await page.evaluate((t0) => fetch('/rec/1/range?from=' + new Date(Date.now() - 3600000).toISOString() + '&to=' + new Date(Date.now() + 3600000).toISOString()).then((r) => r.json()).then((j) => ({ cible: t0, verrouilles: j.segments.filter((s) => s.locked).map((s) => s.start.slice(11, 19)), evenements: j.events.map((e) => [e.start.slice(11, 19), e.end.slice(11, 19), e.locked]) })), target.start)));
    ok(await locked() === l0, 'plage libérée : segments verrouillés ' + l1 + ' → ' + (await locked()) + ' (les segments d\'un événement conservé restent protégés)');
    await page.click('#markclear');
    // deux caméras lues en même temps, sur une même horloge
    await page.goto('https://127.0.0.1/lecture?cams=1,2');
    await page.waitForFunction(() => window.NvrPlayback && window.NvrPlayback.state.ready && window.NvrPlayback.state.lanes === 2 && window.NvrPlayback.state.segs >= 4, null, { timeout: 20000 });
    const c2 = await page.evaluate(() => fetch('/rec/2/range?from=' + new Date(Date.now() - 3600000).toISOString() + '&to=' + new Date(Date.now() + 3600000).toISOString()).then((r) => r.json()).then((j) => j.segments));
    const both = Date.parse(c2[Math.max(0, c2.length - 12)].start) + 2000;       // un instant couvert par les deux caméras, avec au moins 30 s de lecture devant
    await page.evaluate((t) => window.NvrPlayback.seek(t, true), both);
    ok(await page.waitForFunction(() => { const vs = [...document.querySelectorAll('.lane')].map((l) => [...l.querySelectorAll('video')].find((x) => !x.hidden)); return vs.length === 2 && vs.every((v) => v.videoWidth === 1280 && v.currentTime > 0.5 && !v.paused); }, null, { timeout: 20000 }).then(() => true).catch(() => false), '2 caméras : les deux voies décodent et avancent');
    await page.waitForTimeout(6000);
    const sync = await page.evaluate(() => { const st = window.NvrPlayback.state; return { cur: st.cur, segs: st.laneSegs, t: [...document.querySelectorAll('.lane')].map((l) => [...l.querySelectorAll('video')].find((x) => !x.hidden).currentTime) }; });
    if (!sync.segs.every(Boolean)) console.log('   diagnostic 2 caméras :', JSON.stringify(await S()), 'c2[0]=', c2[0].start, 'both=', new Date(both).toISOString());
    ok(sync.segs.length === 2 && sync.segs.every(Boolean), '2 caméras : un segment actif par voie (' + JSON.stringify(sync.segs) + ')');
    const clk = await page.evaluate(() => window.NvrPlayback.state.laneClock.concat([window.NvrPlayback.state.cur]));
    ok(clk.every((c) => c !== null) && Math.abs(clk[0] - clk[1]) < 1500 && Math.abs(clk[0] - clk[2]) < 1500, '2 caméras : les deux voies restent synchronisées (écart ' + Math.round(Math.abs(clk[0] - clk[1])) + ' ms après 6 s de lecture)');
    await page.click('#speed', { force: true }); await page.selectOption('#speed', '4'); await page.waitForTimeout(800);
    ok(await page.evaluate(() => [...document.querySelectorAll('.pbvideo')].filter((v) => !v.hidden).every((v) => v.playbackRate === 4)), '2 caméras : vitesse ×4 appliquée aux deux voies');
    await page.selectOption('#speed', '1');
    await page.click('#play'); await page.waitForTimeout(300);                                             // pause avant de mesurer
    const sync2 = (await S()).cur;
    await page.click('#back10'); await page.waitForTimeout(1500);
    const after = await page.evaluate(() => { const st = window.NvrPlayback.state; return { cur: st.cur, d: [...document.querySelectorAll('.lane')].map((l) => { const v = [...l.querySelectorAll('video')].find((x) => !x.hidden); return v.currentTime; }), segStart: null }; });
    ok(sync2 - after.cur > 8000 && sync2 - after.cur < 12500 && after.d.every((t) => t >= 0), '2 caméras : « −10 s » recule les deux voies (curseur ' + Math.round((sync2 - after.cur) / 1000) + ' s en arrière)');
    // téléphone : glisser du temps au doigt (chronologie zoomée), appui sur la chronologie, pincement pour zoomer
    {
      const mctx = await browser.newContext({ ...devices['Pixel 7'], ignoreHTTPSErrors: true, storageState: await ctx.storageState() });
      const mp = await mctx.newPage(); const cdp = await mctx.newCDPSession(mp);
      const touch = (type, pts) => cdp.send('Input.dispatchTouchEvent', { type, touchPoints: pts.map((q, i) => ({ x: q[0], y: q[1], id: i })) });
      await mp.goto('https://127.0.0.1/lecture?camera=1');
      await mp.waitForFunction(() => window.NvrPlayback && window.NvrPlayback.state.ready && window.NvrPlayback.state.segs >= 8, null, { timeout: 20000 });
      const MS = () => mp.evaluate(() => window.NvrPlayback.state);
      const box = await mp.locator('#tl').boundingBox(); const ty = box.y + 24;
      const segsM = await mp.evaluate(() => fetch('/rec/1/range?from=' + new Date(Date.now() - 3600000).toISOString() + '&to=' + new Date(Date.now() + 3600000).toISOString()).then((r) => r.json()).then((j) => j.segments));
      await mp.evaluate((t) => window.NvrPlayback.seek(t, false), Date.parse(segsM[3].start) + 1000);
      const lv0 = (await MS()).level;
      const cx = box.x + box.width / 2;
      await touch('touchStart', [[cx - 30, ty], [cx + 30, ty]]);
      for (let i = 1; i <= 8; i++) await touch('touchMove', [[cx - 30 - i * 12, ty], [cx + 30 + i * 12, ty]]);
      await touch('touchEnd', []);
      await mp.waitForTimeout(300);
      ok((await MS()).level < lv0, 'téléphone : pincement à deux doigts = zoom avant (niveau ' + lv0 + ' → ' + (await MS()).level + ')');
      const SPANS = [60, 300, 900, 3600, 21600, 86400].map((v) => v * 1000);
      while ((await MS()).level > 1) await mp.click('#zin');
      while ((await MS()).level < 1) await mp.click('#zout');
      await mp.evaluate((t) => window.NvrPlayback.seek(t, false), Date.parse(segsM[segsM.length - 12].start) + 1000);
      await mp.waitForTimeout(300);
      const c0 = (await MS()).cur, span = SPANS[1];
      await touch('touchStart', [[cx - 80, ty]]);
      for (let i = 1; i <= 10; i++) await touch('touchMove', [[cx - 80 + i * 16, ty]]);
      await mp.waitForTimeout(300);
      const during = (await MS()).cur;
      await touch('touchEnd', []);
      await mp.waitForTimeout(600);
      const expected = (160 / box.width) * span;                         // 160 px vers la droite = on remonte le temps d'autant
      ok(Math.abs((c0 - during) - expected) < expected * 0.12 + 1500, 'téléphone : glisser 160 px vers la droite recule le temps de ' + Math.round((c0 - during) / 1000) + ' s (attendu ≈ ' + Math.round(expected / 1000) + ' s)');
      ok((await MS()).activeSeg !== null, 'téléphone : relâcher replace la lecture sur un enregistrement à l\'instant atteint');
      await mp.evaluate((t) => window.NvrPlayback.seek(t, false), Date.parse(segsM[segsM.length - 12].start) + 1000);
      await mp.waitForTimeout(300);
      const before = (await MS()).cur;
      await touch('touchStart', [[cx - 100, ty]]); await touch('touchEnd', []);
      await mp.waitForTimeout(500);
      const tapExpected = before - (100 / box.width) * span;
      ok(Math.abs((await MS()).cur - tapExpected) < (25 / box.width) * span + 2500, 'téléphone : un appui à 100 px à gauche du curseur saute ' + Math.round((before - (await MS()).cur) / 1000) + ' s en arrière (attendu ≈ ' + Math.round((before - tapExpected) / 1000) + ' s)');
      await mp.screenshot({ path: W + '/mobile_relecture.png' });
      await mctx.close();
    }
    await page.click('#camchips [data-cam="2"]'); await page.waitForFunction(() => window.NvrPlayback.state.lanes === 1, null, { timeout: 5000 });
    ok(true, 'caméra retirée de la lecture synchronisée');
    await page.goto('https://127.0.0.1/');
  }

  // 6g. Enregistrement « sur événement » et « selon un planning » (vrai FFmpeg, vraie détection, vrai planning)
  {
    const csrfPost = (url, body) => page.evaluate(([u, b]) => fetch(u, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify(b) }).then(async (r) => [r.status, await r.json().catch(() => ({}))]), [url, body]);
    const state = () => page.evaluate(() => fetch('/stockage/etat').then((r) => r.json()));
    const segs2 = () => page.evaluate(() => fetch('/rec/2/range?from=' + new Date(Date.now() - 7200000).toISOString() + '&to=' + new Date(Date.now() + 3600000).toISOString()).then((r) => r.json()).then((j) => j.segments.map((s) => Date.parse(s.start))));
    await page.goto('https://127.0.0.1/');
    let r = await csrfPost('/cameras/2/enregistrement', { mode: 'event', audio: false });
    ok(r[0] === 422 && /détection/.test(r[1].message || ''), 'mode « sur événement » refusé tant que la détection est coupée : ' + (r[1].message || '').slice(0, 60));
    ok((await csrfPost('/cameras/2/detection', { enabled: true, sensitivity: 6, pre_s: 5, post_s: 6, zones: [], masks: [] }))[0] === 200, 'détection activée sur la caméra 2');
    const before = await segs2(); const switchedAt = Date.now();
    ok((await csrfPost('/cameras/2/enregistrement', { mode: 'event', audio: false }))[0] === 200, 'caméra 2 : enregistrement sur événement');
    let st = await state();
    for (let i = 0; i < 20 && st.modes['2'] !== 'event'; i++) { await page.waitForTimeout(500); st = await state(); }
    ok(st.modes['2'] === 'event' && !st.cameras['2'], 'mode effectif « event », plus aucun enregistreur continu sur la caméra 2 : ' + JSON.stringify({ mode: st.modes['2'], rec: st.cameras['2'] || null }));
    await page.waitForTimeout(4000);
    ok((await segs2()).filter((t) => t > switchedAt).length === 0, 'rien n\'est écrit sur le disque tant qu\'il ne se passe rien');
    let evs2 = [];                                                    // événements de la caméra 2 dont le clip est prêt, du plus ancien au plus récent
    for (let i = 0; i < 100 && evs2.length < 2; i++) { await page.waitForTimeout(1500); evs2 = (await page.evaluate(() => fetch('/evenements/liste?camera=2').then((r) => r.json()).then((j) => j.events))).filter((e) => e.has_clip).reverse(); }
    ok(evs2.length >= 2, 'des événements de la caméra 2 sont détectés, avec leur clip (' + evs2.length + ')');
    await page.waitForTimeout(5000);
    const after = (await segs2()).filter((t) => t > switchedAt).sort();
    const ev1 = Date.parse(evs2[0].start), evB = Date.parse(evs2[1].start);
    ok(after.length >= 5 && after[0] <= ev1 + 12000, 'segments réels écrits à partir du premier événement (' + after.length + ' segments ; le tout premier événement peut précéder de quelques secondes le démarrage du tampon)');
    ok(after.some((t) => t <= evB - 3000 && evB - 3000 < t + 2500), 'événement suivant (tampon en régime établi) : l\'« avant » est enregistré (une image 3 s avant le début est couverte)');
    const ev2 = evs2[1];
    const evStart = Date.parse(ev2.start);
    await page.goto('https://127.0.0.1/lecture?cams=2&t=' + encodeURIComponent(new Date(evStart - 3000).toISOString()));
    await page.waitForFunction(() => window.NvrPlayback && window.NvrPlayback.state.ready, null, { timeout: 15000 });
    ok(await page.waitForFunction(() => { const v = [...document.querySelectorAll('.pbvideo')].find((x) => !x.hidden); return v && v.videoWidth === 1280 && v.currentTime > 0.3; }, null, { timeout: 20000 }).then(() => true).catch(() => false), 'la relecture lit l\'enregistrement sur événement de la caméra 2');
    await page.goto('https://127.0.0.1/');
    // planning : une plage qui couvre l'instant présent (continu), puis une plage qui ne le couvre pas
    const all = [1, 2, 3, 4, 5, 6, 7];
    r = await csrfPost('/cameras/2/enregistrement', { mode: 'schedule', audio: false, schedule: { windows: [{ days: all, from: '00:00', to: '24:00', mode: 'continuous' }] } });
    ok(r[0] === 200, 'planning « 24 h/24 continu » enregistré');
    for (let i = 0; i < 40 && !((await state()).cameras['2'] && (await state()).cameras['2'].state === 'recording'); i++) await page.waitForTimeout(500);
    st = await state();
    ok(st.modes['2'] === 'continuous' && st.cameras['2'] && st.cameras['2'].state === 'recording', 'le planning démarre l\'enregistrement continu : ' + JSON.stringify({ mode: st.modes['2'], rec: st.cameras['2'] && st.cameras['2'].state }));
    const hh = parseInt(new Intl.DateTimeFormat('en-GB', { timeZone: 'Europe/Paris', hour: '2-digit', hourCycle: 'h23' }).format(new Date()), 10);
    const p2 = (n) => String((hh + n) % 24).padStart(2, '0') + ':00';
    r = await csrfPost('/cameras/2/enregistrement', { mode: 'schedule', audio: false, schedule: { windows: [{ days: all, from: p2(2), to: p2(3), mode: 'continuous' }] } });
    ok(r[0] === 200, 'planning hors de l\'heure actuelle (' + p2(2) + ' → ' + p2(3) + ') enregistré');
    for (let i = 0; i < 30 && (await state()).cameras['2']; i++) await page.waitForTimeout(500);
    st = await state();
    ok(st.modes['2'] === 'off' && !st.cameras['2'], 'hors plage : l\'enregistrement s\'arrête : ' + JSON.stringify({ mode: st.modes['2'], rec: st.cameras['2'] || null }));
    ok((await csrfPost('/cameras/2/enregistrement', { mode: 'schedule', audio: false, schedule: { windows: [{ days: [1], from: '25:00', to: '26:00', mode: 'continuous' }] } }))[0] === 422, 'planning invalide refusé');
    ok((await csrfPost('/cameras/2/enregistrement', { mode: 'off', audio: false }))[0] === 200, 'caméra 2 remise à « arrêté »');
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
