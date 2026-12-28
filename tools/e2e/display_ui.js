// Écran d'affichage sans compte, en conditions réelles : Nginx (auth_request) + go2rtc + vrai navigateur.
// Un navigateur « administrateur » associe un second navigateur « télévision » (aucune session) par code ; la télévision affiche les flux, reste limitée aux caméras choisies
// et au flux secondaire, ne peut rien ouvrir d'autre, puis perd tout accès à la révocation.
// Lancer : E2E_SCRIPT=display_ui.js NVR_GO2RTC_BIN=… NVR_PY=… bash tools/e2e/run.sh
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const W = process.env.W;
const totp = () => execFileSync('php', ['-r', 'require "/home/user/abcam/app/vendor/autoload.php"; echo App\\Support\\Totp::code(trim(file_get_contents($argv[1])));', `${W}/sec_adm`]).toString();
let failed = 0; const ok = (c, m) => { console.log((c ? 'OK   ' : 'ÉCHEC') + ' ' + m); if (!c) failed++; };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const playing = (page, i) => page.evaluate((n) => { const v = document.querySelectorAll('#grid video')[n]; return !!v && v.videoWidth > 0 && v.currentTime > 0.5; }, i);
const waitPlaying = async (page, i, ms = 30000) => { const end = Date.now() + ms; while (Date.now() < end) { if (await playing(page, i)) return true; await sleep(300); } return false; };
const wsTry = (page, src) => page.evaluate((s) => new Promise((res) => { const w = new WebSocket('wss://' + location.host + '/_s/ws?src=' + s); const t = setTimeout(() => res('timeout'), 8000); w.onopen = () => { clearTimeout(t); w.close(); res('open'); }; w.onerror = () => { clearTimeout(t); res('refusé'); }; }), src);
const pairCode = (page) => page.evaluate(() => (document.getElementById('pair_code') || {}).textContent || '').catch(() => '');
const CODE = /^[A-Z2-9]{4}-[A-Z2-9]{4}$/;
(async () => {
  const browser = await chromium.launch({ channel: 'chromium', args: ['--ignore-certificate-errors', '--autoplay-policy=no-user-gesture-required'] });
  const adminCtx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1100, height: 1500 } }); const admin = await adminCtx.newPage();
  const tvCtx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1280, height: 720 } }); const tv = await tvCtx.newPage();
  const errors = []; [admin, tv].forEach((p) => p.on('pageerror', (e) => errors.push(String(e))));
  await admin.goto('https://127.0.0.1/connexion'); await admin.fill('#login', 'adm'); await admin.fill('#password', 'un-mot-de-passe-long'); await admin.click('button'); await admin.waitForURL('**/connexion/code');
  await admin.fill('#code', totp()); await admin.click('button'); await admin.waitForURL('https://127.0.0.1/');

  // 1. la télévision ouvre /ecran : elle affiche un code, sans connexion
  await tv.goto('https://127.0.0.1/ecran'); await tv.waitForFunction(() => /^[A-Z2-9]{4}-[A-Z2-9]{4}$/.test(document.getElementById('pair_code').textContent), null, { timeout: 15000 });
  const code = await pairCode(tv);
  ok(/^[A-HJKMNP-Z2-9]{4}-[A-HJKMNP-Z2-9]{4}$/.test(code), 'la télévision affiche un code lisible : ' + code);
  const tvCookies = (await tvCtx.cookies()).map((c) => c.name);
  ok(!tvCookies.some((n) => /session|xsrf/i.test(n)), 'aucun cookie de session créé côté télévision : ' + JSON.stringify(tvCookies));
  await tv.goto('https://127.0.0.1/'); ok(/\/connexion/.test(tv.url()), 'la télévision non associée est renvoyée à la connexion partout ailleurs');
  await tv.goto('https://127.0.0.1/ecran'); await tv.waitForFunction(() => /^[A-Z2-9]{4}-[A-Z2-9]{4}$/.test(document.getElementById('pair_code').textContent), null, { timeout: 15000 });
  const code2 = await pairCode(tv);

  // 2. l'administrateur saisit le code
  await admin.goto('https://127.0.0.1/admin/ecrans'); await admin.waitForSelector('#d_cams input');
  await admin.fill('#d_code', code2.replace('-', '').toLowerCase()); await admin.fill('#d_name', 'Salon');
  const boxes = await admin.$$('#d_cams input'); ok(boxes.length === 2, 'les deux caméras sont proposées');
  for (const b of boxes) await b.check();
  await admin.selectOption('#d_size', '4'); await admin.click('#d_save');
  await admin.waitForFunction(() => /Écran associé/.test(document.getElementById('d_msg').textContent), null, { timeout: 15000 });
  ok(true, 'association acceptée avec le code saisi en minuscules');
  await admin.waitForSelector('#dsp_list .card');

  // 3. la télévision passe seule en affichage
  await tv.waitForSelector('#grid video', { timeout: 30000, state: 'attached' });
  ok((await tv.$$('#grid video')).length === 2, 'la télévision affiche 2 cases sans aucune connexion');
  ok(await waitPlaying(tv, 0), 'image décodée dans la case 1 (flux autorisé par le cookie d\'écran via auth_request)');
  ok(await waitPlaying(tv, 1), 'image décodée dans la case 2');
  const w = await tv.evaluate(() => document.querySelector('#grid video').videoWidth);
  ok(w === 640, 'flux secondaire en grille (640 px, obtenu : ' + w + ')');
  ok(/^\d{2}:\d{2}$/.test(await tv.textContent('#clock')), 'horloge affichée');
  ok((await tv.$$eval('.cell .name', (n) => n.map((x) => x.textContent))).join() === 'Entrée,Jardin', 'noms des caméras affichés');
  const ck = (await tvCtx.cookies()).find((c) => c.name === 'nvr_display');
  ok(ck && ck.httpOnly && ck.secure && ck.expires > Date.now() / 1000 + 86400 * 300, 'cookie d\'écran : HttpOnly, Secure, échéance de ' + Math.round((ck.expires - Date.now() / 1000) / 86400) + ' jours (plafond du navigateur), renouvelée à chaque lecture');
  const tvHtml = await tv.content(); ok(!/192\.168\.77/.test(tvHtml) && !/secret/.test(tvHtml), 'aucune adresse ni identifiant de caméra dans la page');

  // 4. tout le reste est fermé à cette télévision
  const st = await tv.evaluate(async () => { const g = async (u, o) => (await fetch(u, { redirect: 'manual', ...o })).status; return { home: await g('/'), cams: await g('/cameras'), ev: await g('/evenements/liste', { headers: { Accept: 'application/json' } }), adm: await g('/admin/ecrans/etat', { headers: { Accept: 'application/json' } }) }; });
  ok(Object.values(st).every((s) => [0, 302, 401, 403].includes(s)), 'pages, API et administration refusées à la télévision : ' + JSON.stringify(st));
  const main = await wsTry(tv, 'cam1_main'); ok(main === 'refusé', 'flux PRINCIPAL refusé (non autorisé pour cet écran) : ' + main);
  const sub = await wsTry(tv, 'cam1_sub'); ok(sub === 'open', 'flux secondaire accepté : ' + sub);

  // 5. la liste d'administration montre l'écran en ligne, puis révocation
  await admin.goto('https://127.0.0.1/admin/ecrans'); await admin.waitForSelector('#dsp_list .card');
  const row = await admin.textContent('#dsp_list'); ok(/Salon/.test(row) && /en ligne/.test(row), 'l\'administrateur voit « Salon » en ligne : ' + row.replace(/\s+/g, ' ').slice(0, 120));
  admin.on('dialog', (d) => d.accept());
  await admin.click('#dsp_list button:has-text("Révoquer")');
  await admin.waitForFunction(() => /révoqué/.test(document.getElementById('dsp_list').textContent), null, { timeout: 15000 });
  const t0 = Date.now(); let back = false;
  while (Date.now() - t0 < 60000) { if (CODE.test(await pairCode(tv))) { back = true; break; } await sleep(1000); }
  ok(back, 'après révocation la télévision revient à l\'appairage en ' + Math.round((Date.now() - t0) / 1000) + ' s');
  const after = await wsTry(tv, 'cam1_sub'); ok(after === 'refusé', 'flux refusé après révocation : ' + after);
  ok(errors.length === 0, 'aucune erreur JavaScript' + (errors.length ? ' : ' + errors.join(' | ') : ''));
  await browser.close(); console.log(failed ? `${failed} échec(s)` : 'Tout est vert'); process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
