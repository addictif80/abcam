// Reconnaissance de visages en conditions réelles : une caméra qui montre UN visage (image fournie par E2E_FACE_IMAGE, jamais dans le dépôt), vrai nvr-core + modèles,
// vrai navigateur. Détection → personne anonyme + vignette → nom donné dans la page → la même personne est reconnue à l'événement suivant → fusion, séparation, effacement.
// Lancer : E2E_FACE_IMAGE=/chemin/visage.jpg NVR_FACE_MODELS=/dossier/des/modeles E2E_SCRIPT=faces_ui.js NVR_GO2RTC_BIN=… NVR_PY=… bash tools/e2e/run.sh
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const fs = require('fs');
const W = process.env.W;
const totp = () => execFileSync('php', ['-r', 'require "/home/user/abcam/app/vendor/autoload.php"; echo App\\Support\\Totp::code(trim(file_get_contents($argv[1])));', `${W}/sec_adm`]).toString();
let failed = 0; const ok = (c, m) => { console.log((c ? 'OK   ' : 'ÉCHEC') + ' ' + m); if (!c) failed++; };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const sql = (q) => JSON.parse(execFileSync(process.env.NVR_PY, ['-c', `import sqlite3, json; c = sqlite3.connect("${W}/db.sqlite"); c.row_factory = sqlite3.Row; print(json.dumps([dict(r) for r in c.execute(${JSON.stringify(q)})]))`]).toString());
(async () => {
  const browser = await chromium.launch({ channel: 'chromium', args: ['--ignore-certificate-errors'] });
  const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1200, height: 1700 } }); const page = await ctx.newPage();
  const errors = []; page.on('pageerror', (e) => errors.push(String(e))); page.on('dialog', (d) => d.accept());
  await page.goto('https://127.0.0.1/connexion'); await page.fill('#login', 'adm'); await page.fill('#password', 'un-mot-de-passe-long'); await page.click('button'); await page.waitForURL('**/connexion/code');
  await page.fill('#code', totp()); await page.click('button'); await page.waitForURL('https://127.0.0.1/');
  const post = (url, body) => page.evaluate(([u, b]) => fetch(u, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify(b) }).then((r) => r.json().then((j) => ({ s: r.status, j }))), [url, body]);

  // 1. réglages : activation globale + par caméra (avertissement à accepter)
  await page.goto('https://127.0.0.1/personnes'); await page.waitForSelector('#prs_settings');
  ok(!(await page.isVisible('#prs_engine')) || !/pas installé/.test(await page.textContent('#prs_engine')), 'moteur de reconnaissance disponible (modèles installés)');
  await page.check('#s_on');
  const c1 = await page.$('#fc_1'); await c1.check();
  await page.click('#s_save'); await page.waitForFunction(() => /Enregistré|ack|avertissement|confirmer/.test(document.getElementById('s_msg').textContent), null, { timeout: 15000 });
  ok(/confirmer|avertissement/.test(await page.textContent('#s_msg')), 'sans accepter l\'avertissement, la caméra n\'est pas activée : « ' + (await page.textContent('#s_msg')) + ' »');
  await page.check('#fa_1'); await page.click('#s_save');
  await page.waitForFunction(() => /Enregistré/.test(document.getElementById('s_msg').textContent), null, { timeout: 15000 });
  ok(true, 'reconnaissance activée sur la caméra 1 après acceptation de l\'avertissement');
  await page.waitForLoadState('load'); await sleep(2500);

  // 2. une détection → une personne anonyme avec vignette
  await post('/cameras/1/enregistrement', { mode: 'continuous', audio: false });
  await post('/cameras/1/detection', { enabled: true, sensitivity: 8, pre_s: 5, post_s: 6, zones: [], masks: [] });
  let persons = []; for (let t = 0; t < 120000 && !persons.length; t += 2000) { persons = sql('select id, name from persons'); if (!persons.length) await sleep(2000); }
  ok(persons.length === 1 && persons[0].name === null, 'un visage détecté crée UNE personne anonyme (' + persons.length + ')');
  const ev1 = sql('select id, faces_status from events order by id')[0];
  ok(ev1 && ['done', 'none', 'pending'].includes(ev1.faces_status), 'l\'événement porte l\'état de l\'analyse : ' + (ev1 && ev1.faces_status));
  const pid = persons[0].id;
  const thumbs = fs.existsSync(`${W}/vol/faces/p${pid}`) ? fs.readdirSync(`${W}/vol/faces/p${pid}`) : [];
  ok(thumbs.length >= 1, thumbs.length + ' vignette(s) écrite(s) sous faces/p' + pid);

  // 3. la page affiche la personne ; la vignette est servie par Nginx (X-Accel) après contrôle des droits
  await page.goto('https://127.0.0.1/personnes'); await page.waitForSelector('.prs-card');
  await page.waitForFunction(() => { const i = document.querySelector('.prs-card img'); return i && i.complete && i.naturalWidth > 20; }, null, { timeout: 15000 });
  ok(true, 'vignette du visage affichée dans la page (servie après contrôle des droits)');
  const anon = await ctxFetch(page, `/personnes/${pid}/vignette/${sql('select id from face_samples where person_id = ' + pid)[0].id}`);
  ok(anon === 200, 'la vignette est servie à un administrateur connecté');
  const noauth = await (await browser.newContext({ ignoreHTTPSErrors: true })).request.get(`https://127.0.0.1/personnes/${pid}/vignette/1`, { maxRedirects: 0 });
  ok([302, 401, 403].includes(noauth.status()), 'et refusée sans connexion (' + noauth.status() + ')');
  const direct = await (await browser.newContext({ ignoreHTTPSErrors: true })).request.get(`https://127.0.0.1/_f/p${pid}/1.jpg`);
  ok(direct.status() === 404, 'l\'adresse interne /_f/ n\'est pas joignable de l\'extérieur (' + direct.status() + ')');

  // 4. on la nomme ; l'événement suivant la reconnaît et la compte
  await page.fill('.prs-card input[aria-label="Nom de la personne"]', 'Marie'); await page.keyboard.press('Enter');
  await page.waitForFunction(() => document.querySelector('.prs-card input[aria-label="Nom de la personne"]').value === 'Marie', null, { timeout: 10000 });
  ok(sql('select name from persons where id = ' + pid)[0].name === 'Marie', 'nom « Marie » enregistré');
  let sightings = 0; for (let t = 0; t < 150000; t += 3000) { sightings = sql('select count(*) as n from face_sightings where person_id = ' + pid)[0].n; if (sightings >= 2) break; await sleep(3000); }
  ok(sightings >= 2, 'Marie est reconnue à un nouvel événement : ' + sightings + ' passages');
  ok(sql('select count(*) as n from persons')[0].n === 1, 'aucune seconde personne créée pour le même visage');
  const evs = await page.evaluate(() => fetch('/evenements/liste').then((r) => r.json()));
  ok(evs.events.some((e) => (e.people || []).includes('Marie')), 'la liste des événements indique « Marie »');
  await page.reload(); await page.waitForSelector('.prs-card');
  const stat = await page.textContent('.prs-stat'); ok(/\d+ aujourd'hui/.test(stat) && /\d+ au total/.test(stat), 'compteurs affichés : ' + stat.replace(/\s+/g, ' ').slice(0, 70));

  // 5. séparation, fusion, effacement (réalisés par nvr-core sur de vraies données)
  const before = sql('select count(*) as n from face_samples where person_id = ' + pid)[0].n;
  if (before >= 2) {
    await page.click('.prs-card .prs-thumbs button:nth-child(2) .x', { force: true });
    await page.waitForFunction(() => document.querySelectorAll('.prs-card').length >= 2, null, { timeout: 10000 });
    const ps = sql('select id, name from persons order by id'); ok(ps.length === 2, 'une image retirée devient une personne à part');
    const other = ps.find((p) => p.id !== pid).id;
    await page.waitForSelector('.prs-card:first-child select'); const sel = await page.$('.prs-card:first-child select');                 // la personne nommée est toujours en premier
    await sel.selectOption(String(other)); await page.waitForFunction(() => document.querySelectorAll('.prs-card').length === 1, null, { timeout: 10000 });
    ok(sql('select count(*) as n from persons')[0].n === 1 && sql('select name from persons')[0].name === 'Marie', 'fusion : la personne nommée est conservée');
    ok(sql('select count(*) as n from face_samples where person_id = ' + pid)[0].n === before, 'toutes les images sont revenues à Marie (' + before + ')');
  } else console.log('INFO une seule image : séparation et fusion non exercées ici (couvertes par les tests unitaires)');
  await page.click('.prs-card button:has-text("Effacer")'); await page.waitForFunction(() => document.querySelectorAll('.prs-card').length === 0, null, { timeout: 10000 });
  ok(sql('select count(*) as n from persons')[0].n === 0 && sql('select count(*) as n from face_samples')[0].n === 0 && sql('select count(*) as n from face_sightings')[0].n === 0, 'effacement : plus aucune empreinte ni passage en base');
  ok(!fs.existsSync(`${W}/vol/faces/p${pid}`) || fs.readdirSync(`${W}/vol/faces/p${pid}`).length === 0, 'effacement : plus aucune vignette sur le disque');
  ok(errors.length === 0, 'aucune erreur JavaScript' + (errors.length ? ' : ' + errors.join(' | ') : ''));
  await browser.close(); console.log(failed ? `${failed} échec(s)` : 'Tout est vert'); process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
async function ctxFetch(page, url) { return page.evaluate((u) => fetch(u).then((r) => r.status), url); }
