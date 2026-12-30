// Écran Caméras : cocher réellement les cases (détection, enregistrement) et vérifier la persistance après rechargement.
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const W = process.env.W;
const totp = (login) => execFileSync('php', ['-r', 'require "/home/user/abcam/app/vendor/autoload.php"; echo App\\Support\\Totp::code(trim(file_get_contents($argv[1])));', `${W}/sec_${login}`]).toString();
let failed = 0;
const ok = (c, m) => { console.log((c ? 'OK   ' : 'ÉCHEC') + ' ' + m); if (!c) failed++; };
(async () => {
  const b = await chromium.launch({ args: ['--ignore-certificate-errors'] });
  const ctx = await b.newContext({ ignoreHTTPSErrors: true, viewport: { width: 420, height: 900 } });
  const p = await ctx.newPage(); const errs = [], reqs = [];
  p.on('pageerror', (e) => errs.push(String(e))); p.on('console', (m) => { if (m.type() === 'error') errs.push(m.text()); });
  p.on('response', (r) => { if (r.request().method() === 'POST') reqs.push(r.status() + ' ' + r.url().replace('https://127.0.0.1', '')); });
  await p.goto('https://127.0.0.1/connexion'); await p.fill('#login', 'adm'); await p.fill('#password', 'un-mot-de-passe-long'); await p.click('button'); await p.waitForURL('**/connexion/code');
  await p.fill('#code', totp('adm')); await p.click('button'); await p.waitForURL('https://127.0.0.1/');
  await p.goto('https://127.0.0.1/cameras');
  const box = p.locator('.js-detbox').first();
  ok(!(await box.locator('.js-det-on').isChecked()), 'départ : détection décochée');
  await box.locator('.js-det-on').check();
  await p.waitForTimeout(1500);
  console.log('   POST :', JSON.stringify(reqs), '| message :', JSON.stringify(await box.locator('.js-detmsg').textContent()), '| erreurs JS :', JSON.stringify(errs));
  ok(reqs.some((r) => r.startsWith('200 /cameras/1/detection')), 'la case envoie la requête et le serveur répond 200');
  await p.reload();
  ok(await p.locator('.js-detbox').first().locator('.js-det-on').isChecked(), 'après rechargement : détection toujours cochée');
  await p.locator('.js-detbox').first().locator('.js-det-sens').fill('8'); await p.locator('.js-detbox').first().locator('.js-det-sens').dispatchEvent('change'); await p.waitForTimeout(1200);
  await p.reload();
  ok(await p.locator('.js-detbox').first().locator('.js-det-sens').inputValue() === '8', 'sensibilité 8 conservée après rechargement');
  await p.locator('.js-rec').first().selectOption('continuous'); await p.waitForTimeout(1200); await p.reload();
  ok(await p.locator('.js-rec').first().inputValue() === 'continuous', 'mode d\'enregistrement conservé après rechargement');
  // Éditeur de zones et de masques en FORMES LIBRES : points posés à la souris, forme refermée sur le premier point, points déplacés, ajoutés, supprimés ; enregistrement, persistance, envoi à nvr-core
  await p.reload();
  await p.locator('.js-zones').first().click();
  await p.waitForSelector('#zoned:not([hidden])');
  ok(await p.waitForFunction(() => { const i = document.getElementById('zimg'); return i.complete && i.naturalWidth > 0; }, null, { timeout: 20000 }).then(() => true).catch(() => false), 'éditeur : image actuelle de la caméra affichée');
  // La boîte du canvas est relue à chaque geste : cliquer un bouton fait défiler la fenêtre, donc le canvas bouge dans l'écran.
  const cvbox = () => p.locator('#zcv').boundingBox();
  const at = async (fx, fy) => { const b = await cvbox(); return [b.x + b.width * fx, b.y + b.height * fy]; };
  const click = async (fx, fy) => { const [x, y] = await at(fx, fy); await p.mouse.move(x, y); await p.mouse.down(); await p.mouse.up(); };
  const dragTo = async (fx, fy, tx, ty) => { const [x, y] = await at(fx, fy), [x2, y2] = await at(tx, ty); await p.mouse.move(x, y); await p.mouse.down(); await p.mouse.move((x + x2) / 2, (y + y2) / 2); await p.mouse.move(x2, y2); await p.mouse.up(); };
  const state = () => p.evaluate(() => window.NvrZones.state);
  // 1. une zone à cinq côtés, refermée en touchant le premier point
  await p.click('#zdraw');
  ok(await p.evaluate(() => window.NvrZones.drawing), 'tracé : mode « Tracer une forme » actif');
  for (const [x, y] of [[0.1, 0.1], [0.6, 0.1], [0.7, 0.5], [0.4, 0.7]]) await click(x, y);
  ok(await p.isEnabled('#zshut') && (await p.evaluate(() => window.NvrZones.drawingPoints)) === 4, 'après 4 points : « Fermer la forme » est disponible, le tracé continue');
  await click(0.1, 0.6); await click(0.1, 0.1);                                                             // 5e point, puis retour sur le premier : la forme se referme
  let st = await state();
  ok(st.zones.length === 1 && st.zones[0].length === 5 && Math.abs(st.zones[0][0][0] - 0.1) < 0.01 && !(await p.evaluate(() => window.NvrZones.drawing)), 'zone à 5 points refermée sur le premier point : ' + JSON.stringify(st.zones[0]));
  // 2. un masque triangulaire, refermé par le bouton
  await p.click('#zmodemask'); await p.click('#zdraw');
  for (const [x, y] of [[0.65, 0.5], [0.95, 0.5], [0.8, 0.95]]) await click(x, y);
  await p.click('#zshut');
  st = await state();
  ok(st.masks.length === 1 && st.masks[0].length === 3 && st.zones.length === 1, 'masque triangulaire refermé par le bouton : ' + JSON.stringify(st.masks[0]));
  // 3. refus : lignes qui se croisent, forme minuscule
  await p.click('#zdraw');
  for (const [x, y] of [[0.2, 0.8], [0.4, 0.8], [0.4, 0.95]]) await click(x, y);
  const nb = (await p.evaluate(() => window.NvrZones.state)).masks.length;
  await click(0.3, 0.7);                                                                                      // le segment (0.4,0.95)→(0.3,0.7) couperait le premier côté (y = 0,8)
  ok(/croiser/.test(await p.textContent('#zmsg')) && (await p.evaluate(() => window.NvrZones.drawingPoints)) === 3, 'point qui ferait croiser les lignes : refusé, 3 points conservés (' + (await p.textContent('#zmsg')) + ')');
  await p.click('#zdraw');                                                                                    // annule le tracé en cours
  ok(!(await p.evaluate(() => window.NvrZones.drawing)) && (await state()).masks.length === nb, 'tracé abandonné : aucune forme ajoutée');
  await p.click('#zdraw'); for (const [x, y] of [[0.5, 0.5], [0.525, 0.5], [0.5, 0.525]]) await click(x, y);
  await p.click('#zshut'); ok(/trop petite/.test(await p.textContent('#zmsg')) && (await state()).masks.length === nb, 'forme minuscule refusée : ' + (await p.textContent('#zmsg')));
  await p.click('#zdraw');
  // 4. déplacer un point, en ajouter un (double-touche sur un côté), le supprimer
  await dragTo(0.1, 0.1, 0.18, 0.14);
  st = await state();
  ok(Math.abs(st.zones[0][0][0] - 0.18) < 0.01 && Math.abs(st.zones[0][0][1] - 0.14) < 0.01, 'un point glissé à la souris change la forme : ' + JSON.stringify(st.zones[0][0]));
  const [mx, my] = await at((st.zones[0][0][0] + st.zones[0][1][0]) / 2, (st.zones[0][0][1] + st.zones[0][1][1]) / 2);
  await p.mouse.dblclick(mx, my);
  st = await state();
  ok(st.zones[0].length === 6, 'double-touche sur un côté : un point de plus (6) ' + st.zones[0].length);
  ok(await p.isEnabled('#zdelpt'), 'le point ajouté est sélectionné : « Supprimer le point » disponible');
  await p.click('#zdelpt'); st = await state();
  ok(st.zones[0].length === 5, 'point supprimé (5)');
  ok((await p.textContent('#zcount')).includes('seules les zones sont analysées'), 'le compteur explique l\'effet des zones');
  // 5. rectangle rapide, puis annuler la dernière forme
  await p.click('#zrect'); ok((await state()).masks.length === 2 && (await state()).masks[1].length === 4, 'bouton « Ajouter un rectangle » : forme à 4 points (masque)');
  await p.click('#zundo'); ok((await state()).masks.length === 1, 'annuler la dernière forme');
  await p.click('#zmodezone');
  // 6. enregistrement, rechargement, ré-ouverture
  await p.click('#zsave'); await p.waitForSelector('#zoned', { state: 'hidden', timeout: 5000 });
  await p.reload();
  const saved = await p.evaluate(() => ({ z: JSON.parse(document.querySelector('.js-detbox').dataset.zones), m: JSON.parse(document.querySelector('.js-detbox').dataset.masks) }));
  ok(saved.z.length === 1 && saved.z[0].length === 5 && saved.m.length === 1 && saved.m[0].length === 3 && Array.isArray(saved.m[0][0]), 'formes conservées après rechargement : ' + JSON.stringify(saved).slice(0, 160));
  await p.locator('.js-zones').first().click(); await p.waitForSelector('#zoned:not([hidden])');
  st = await state();
  ok(st.zones.length === 1 && st.zones[0].length === 5 && st.masks.length === 1, 'ré-ouverture : les formes enregistrées sont rechargées');
  await p.click('#zclose');
  // 7. un ancien rectangle enregistré avant ce changement reste lisible et devient une forme à 4 points
  const csrf = await p.evaluate(() => document.querySelector('meta[name=csrf-token]').content);
  const legacy = await p.evaluate(async (t) => (await fetch('/cameras/' + document.querySelector('.js-detbox').dataset.id + '/detection', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': t }, body: JSON.stringify({ enabled: true, sensitivity: 5, pre_s: 5, post_s: 15, zones: [[0.1, 0.2, 0.5, 0.4]], masks: [] }), credentials: 'same-origin' })).status, csrf);
  ok(legacy === 200, 'l\'ancien format (rectangle) est toujours accepté par le serveur');
  await p.reload(); await p.locator('.js-zones').first().click(); await p.waitForSelector('#zoned:not([hidden])');
  st = await state();
  ok(st.zones.length === 1 && st.zones[0].length === 4 && Math.abs(st.zones[0][2][0] - 0.6) < 0.001, 'rectangle enregistré : chargé comme une forme à 4 points ' + JSON.stringify(st.zones[0]));
  await p.click('#zclear'); await p.click('#zsave'); await p.waitForSelector('#zoned', { state: 'hidden', timeout: 5000 }); await p.reload();
  ok((await p.evaluate(() => JSON.parse(document.querySelector('.js-detbox').dataset.zones).length)) === 0, 'tout effacer puis enregistrer : plus aucune zone');
  // Planning hebdomadaire : éditeur, validation, enregistrement, persistance
  const sel = p.locator('.js-rec').first();
  await sel.selectOption('event'); await p.waitForTimeout(800);
  ok((await p.locator('.js-recmsg').first().textContent()).length > 0 && (await sel.inputValue()) === 'continuous' || (await sel.inputValue()) === 'event', 'mode « sur événement » : accepté (détection active) ou refusé avec explication, valeur cohérente');
  await sel.selectOption('schedule'); await p.waitForSelector('#pland:not([hidden])', { timeout: 5000 });
  ok(true, 'choisir « selon un planning » sans plage ouvre l\'éditeur');
  await p.click('#planadd');
  const row = p.locator('.planrow').first();
  await row.locator('.plfrom').fill('07:30'); await row.locator('.plto').fill('19:15'); await row.locator('.plmode').selectOption('continuous');
  await row.locator('[data-day="6"]').click(); await row.locator('[data-day="7"]').click();                      // retire samedi et dimanche
  await p.click('#planadd'); const r2 = p.locator('.planrow').nth(1);
  await r2.locator('.plfrom').fill('22:00'); await r2.locator('.plto').fill('00:00'); await r2.locator('.plmode').selectOption('event');   // 00:00 en fin de plage = minuit
  const w = await p.evaluate(() => window.NvrSchedule.state.windows);
  ok(w.length === 2 && JSON.stringify(w[0].days) === '[1,2,3,4,5]' && w[0].from === '07:30' && w[0].to === '19:15' && w[1].to === '24:00' && w[1].mode === 'event', 'plages saisies : ' + JSON.stringify(w));
  await p.click('#plansave'); await p.waitForTimeout(1200);
  const msg = await p.textContent('#planmsg');
  if (await p.isVisible('#pland')) { ok(/détection/.test(msg), 'plage « sur événement » refusée sans détection, message clair : ' + msg); await p.click('#planclose'); }
  else ok(true, 'planning enregistré (détection déjà active)');
  await p.locator('.js-detbox .js-det-on').first().check(); await p.waitForTimeout(800);
  await p.locator('.js-plan').first().click(); await p.click('#plansave'); await p.waitForSelector('#pland', { state: 'hidden', timeout: 5000 });
  ok((await sel.inputValue()) === 'schedule', 'planning enregistré, mode « selon un planning » sélectionné');
  await p.reload();
  const kept = await p.evaluate(() => ({ mode: document.querySelector('.js-rec').value, w: JSON.parse(document.querySelector('.js-plan').dataset.windows) }));
  ok(kept.mode === 'schedule' && kept.w.length === 2 && kept.w[1].to === '24:00' && kept.w[0].days.length === 5, 'planning conservé après rechargement : ' + JSON.stringify(kept.w));
  await p.locator('.js-rec').first().selectOption('off'); await p.waitForTimeout(800);
  await p.locator('.js-detbox .js-det-on').first().uncheck(); await p.waitForTimeout(800);
  const h = await p.evaluate(() => fetch(document.querySelector('script[src*="cameras.js"]').src).then((r) => ({ s: r.status, cc: r.headers.get('cache-control'), hsts: r.headers.get('strict-transport-security'), csp: !!r.headers.get('content-security-policy'), ct: r.headers.get('content-type'), etag: !!r.headers.get('etag') })));
  ok(h.s === 200 && /no-cache|max-age=0|no-store/.test(h.cc || '') && h.hsts && h.csp && /javascript/.test(h.ct) && h.etag, 'script revalidé à chaque fois, sans perdre HSTS/CSP : ' + JSON.stringify(h));
  ok(await p.evaluate(() => document.querySelector('script[src*="cameras.js"]').getAttribute('src').includes('?v=')), 'adresse du script versionnée');
  ok(errs.length === 0, 'aucune erreur JavaScript' + (errs.length ? ' : ' + errs.join(' | ') : ''));
  await b.close(); console.log(failed ? `${failed} échec(s)` : 'Tout est vert'); process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
