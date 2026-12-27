// Lumière et sirène dans le direct (vrai navigateur, vraie page ; les réponses de la CAMÉRA sont simulées côté navigateur car aucune caméra Tapo n'est disponible ici).
// Lancer : E2E_SCRIPT=light_ui.js NVR_GO2RTC_BIN=… NVR_PY=… bash tools/e2e/run.sh
const { chromium, devices } = require('playwright');
const { execFileSync } = require('child_process');
const W = process.env.W;
const totp = () => execFileSync('php', ['-r', 'require "/home/user/abcam/app/vendor/autoload.php"; echo App\\Support\\Totp::code(trim(file_get_contents($argv[1])));', `${W}/sec_adm`]).toString();
let failed = 0; const ok = (c, m) => { console.log((c ? 'OK   ' : 'ÉCHEC') + ' ' + m); if (!c) failed++; };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
(async () => {
  const browser = await chromium.launch({ channel: 'chromium', args: ['--ignore-certificate-errors'] });
  for (const [name, opts] of [['PC', { viewport: { width: 1280, height: 800 } }], ['mobile', { ...devices['Pixel 7'] }]]) {
    if (name === 'mobile') await sleep(32000);                                   // un code TOTP ne sert qu'une fois : on attend le suivant
    const ctx = await browser.newContext({ ignoreHTTPSErrors: true, ...opts }); const page = await ctx.newPage(); const errors = []; page.on('pageerror', (e) => errors.push(String(e)));
    let info = { available: true, light: 'whitelamp', siren: true, on: false, error: null }; const calls = []; let reply = null;
    await page.route('**/light/*/info', (r) => r.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(info) }));
    await page.route('**/light/*/lumiere', (r) => { calls.push(['lumiere', JSON.parse(r.request().postData())]); r.fulfill(reply || { status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true, on: JSON.parse(r.request().postData()).on, off_in: 120 }) }); });
    await page.route('**/light/*/sirene', (r) => { calls.push(['sirene', JSON.parse(r.request().postData())]); r.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true, on: JSON.parse(r.request().postData()).on, off_in: 15 }) }); });
    await page.goto('https://127.0.0.1/connexion'); await page.fill('#login', 'adm'); await page.fill('#password', 'un-mot-de-passe-long'); await page.click('button'); await page.waitForURL('**/connexion/code');
    await page.fill('#code', totp()); await page.click('button'); await page.waitForURL('https://127.0.0.1/');
    await page.waitForSelector('.tile'); await page.click('.tile:nth-child(1)'); await page.waitForSelector('#full:not([hidden])');
    await page.waitForFunction(() => !document.getElementById('lightbox').hidden, null, { timeout: 15000 }).catch(() => {});
    ok(await page.isVisible('#lightbox') && await page.isVisible('#lton') && await page.isVisible('#siren') && await page.isVisible('#ltdur'), name + ' : la caméra confirme la fonction → lumière et sirène affichées');
    await page.screenshot({ path: `${W}/light_${name}.png` });
    await page.click('#lton'); await page.waitForFunction(() => /Éteindre/.test(document.getElementById('ltlabel').textContent), null, { timeout: 5000 });
    ok(calls.length === 1 && calls[0][0] === 'lumiere' && calls[0][1].on === true && calls[0][1].seconds === 120, name + ' : « Allumer » envoie {on, durée 120 s} : ' + JSON.stringify(calls[0]));
    ok(/Extinction automatique/.test(await page.textContent('#lightmsg')), name + ' : le message annonce l\'extinction automatique');
    await page.selectOption('#ltdur', '300'); await page.click('#lton'); await page.waitForFunction(() => /Allumer/.test(document.getElementById('ltlabel').textContent), null, { timeout: 5000 });
    ok(calls[1][1].on === false && calls[1][1].seconds === null, name + ' : « Éteindre » envoie {on:false}');
    await page.selectOption('#ltdur', '300'); await page.click('#lton'); await page.waitForTimeout(400);
    ok(calls[2][1].seconds === 300, name + ' : la durée choisie (5 min) est transmise');
    page.once('dialog', (d) => d.dismiss()); await page.click('#siren'); await page.waitForTimeout(500);
    ok(!calls.some((c) => c[0] === 'sirene'), name + ' : sirène refusée à la confirmation → rien envoyé');
    page.once('dialog', (d) => d.accept()); await page.click('#siren'); await page.waitForFunction(() => /Arrêter/.test(document.getElementById('sirenlabel').textContent), null, { timeout: 5000 });
    ok(calls.at(-1)[0] === 'sirene' && calls.at(-1)[1].on === true && calls.at(-1)[1].seconds === 15, name + ' : sirène confirmée → envoyée pour 15 s');
    await page.click('#siren'); await page.waitForFunction(() => /^Sirène$/.test(document.getElementById('sirenlabel').textContent), null, { timeout: 5000 });
    ok(calls.at(-1)[1].on === false, name + ' : « Arrêter la sirène » sans confirmation');
    reply = { status: 502, contentType: 'application/json', body: JSON.stringify({ ok: false, code: 'auth', message: 'Identifiants de la caméra refusés pour le pilotage Tapo (compte caméra).' }) };
    const label = await page.textContent('#ltlabel'); await page.click('#lton'); await page.waitForFunction(() => /refusés/.test(document.getElementById('lightmsg').textContent), null, { timeout: 5000 });
    ok((await page.textContent('#ltlabel')) === label, name + ' : commande refusée → message clair, l\'état affiché ne change pas');
    // Caméra sans la fonction : rien d'affiché ; caméra à lumière seule : pas de sirène
    await page.click('#fullclose'); info = { available: false, light: null, siren: false, on: null, error: null };
    await page.click('.tile:nth-child(2)'); await page.waitForSelector('#full:not([hidden])'); await sleep(1500);
    ok(!(await page.isVisible('#lightbox')), name + ' : caméra sans lumière ni sirène → aucune commande affichée');
    await page.click('#fullclose'); info = { available: true, light: 'floodlight', siren: false, on: null, error: null };
    await page.click('.tile:nth-child(1)'); await page.waitForSelector('#full:not([hidden])'); await page.waitForFunction(() => !document.getElementById('lightbox').hidden, null, { timeout: 10000 });
    ok(await page.isVisible('#lton') && !(await page.isVisible('#siren')), name + ' : projecteur seul → pas de bouton sirène');
    ok(errors.length === 0, name + ' : aucune erreur JavaScript' + (errors.length ? ' : ' + errors.join(' | ') : ''));
    await ctx.close();
  }
  await browser.close(); console.log(failed ? `${failed} échec(s)` : 'Tout est vert'); process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
