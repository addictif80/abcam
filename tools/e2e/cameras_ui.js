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
  // Éditeur de zones et de masques : dessin réel à la souris, enregistrement, persistance, envoi à nvr-core
  await p.reload();
  await p.locator('.js-zones').first().click();
  await p.waitForSelector('#zoned:not([hidden])');
  ok(await p.waitForFunction(() => { const i = document.getElementById('zimg'); return i.complete && i.naturalWidth > 0; }, null, { timeout: 20000 }).then(() => true).catch(() => false), 'éditeur : image actuelle de la caméra affichée');
  const cvb = await p.locator('#zcv').boundingBox();
  const drag = async (fx, fy, tx, ty) => { await p.mouse.move(cvb.x + cvb.width * fx, cvb.y + cvb.height * fy); await p.mouse.down(); await p.mouse.move(cvb.x + cvb.width * (fx + tx) / 2, cvb.y + cvb.height * (fy + ty) / 2); await p.mouse.move(cvb.x + cvb.width * tx, cvb.y + cvb.height * ty); await p.mouse.up(); };
  await drag(0.1, 0.1, 0.6, 0.7);
  await p.click('#zmodemask'); await drag(0.65, 0.5, 0.95, 0.95); await drag(0.01, 0.01, 0.015, 0.015);        // le deuxième trait est trop petit : ignoré
  const st = await p.evaluate(() => window.NvrZones.state);
  ok(st.zones.length === 1 && st.masks.length === 1 && Math.abs(st.zones[0][0] - 0.1) < 0.01 && Math.abs(st.zones[0][2] - 0.5) < 0.01, 'rectangles dessinés : 1 zone, 1 masque, trait minuscule ignoré ' + JSON.stringify(st));
  ok((await p.textContent('#zcount')).includes('seules les zones sont analysées'), 'le compteur explique l\'effet des zones');
  await p.click('#zundo'); ok((await p.evaluate(() => window.NvrZones.state.masks.length)) === 0, 'annuler le dernier masque');
  await p.click('#zmodemask'); await drag(0.65, 0.5, 0.95, 0.95);
  await p.click('#zsave'); await p.waitForSelector('#zoned', { state: 'hidden', timeout: 5000 });
  await p.reload();
  const saved = await p.evaluate(() => ({ z: JSON.parse(document.querySelector('.js-detbox').dataset.zones), m: JSON.parse(document.querySelector('.js-detbox').dataset.masks) }));
  ok(saved.z.length === 1 && saved.m.length === 1 && Math.abs(saved.m[0][0] - 0.65) < 0.01, 'zones et masques conservés après rechargement : ' + JSON.stringify(saved));
  await p.locator('.js-zones').first().click(); await p.waitForSelector('#zoned:not([hidden])');
  ok((await p.evaluate(() => window.NvrZones.state.zones.length)) === 1, 'ré-ouverture : les rectangles enregistrés sont rechargés');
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
