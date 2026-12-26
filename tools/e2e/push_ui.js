// Phase 4 de bout en bout (vrai navigateur, vrai service worker, vrais événements de détection, vrai envoi Web Push vers un service simulé) :
// PWA (manifeste, installation, hors ligne, aucun cache de données), notifications (contenu DÉCHIFFRÉ comme le ferait le téléphone, regroupement, pause,
// image signée, mode Maison / Absent), lien de la notification → relecture à l'instant de l'événement.
// Lancer : E2E_PUSH=1 E2E_SCRIPT=push_ui.js NVR_GO2RTC_BIN=… NVR_PY=… bash tools/e2e/run.sh
const { chromium, devices, request } = require('playwright');
const { execFileSync } = require('child_process');
const crypto = require('crypto');
const fs = require('fs');
const W = process.env.W;
const totp = (login) => execFileSync('php', ['-r', 'require "/home/user/abcam/app/vendor/autoload.php"; echo App\\Support\\Totp::code(trim(file_get_contents($argv[1])));', `${W}/sec_${login}`]).toString();
let failed = 0;
const ok = (c, m) => { console.log((c ? 'OK   ' : 'ÉCHEC') + ' ' + m); if (!c) failed++; };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const b64u = (b) => Buffer.from(b).toString('base64url');
const pushes = () => (fs.existsSync(W + '/push/pushes.jsonl') ? fs.readFileSync(W + '/push/pushes.jsonl', 'utf8').trim().split('\n').filter(Boolean).map((l) => JSON.parse(l)) : []);
const waitPushes = async (n, ms) => { for (let t = 0; t < ms; t += 500) { if (pushes().length >= n) return true; await sleep(500); } return false; };

/** Ce que fait le navigateur du téléphone : déchiffre un message Web Push (RFC 8291, aes128gcm) avec la clé privée de l'abonnement. */
function decrypt(bodyB64, ua, auth) {
  const body = Buffer.from(bodyB64, 'base64');
  const salt = body.subarray(0, 16), idlen = body[20], asPub = body.subarray(21, 21 + idlen), cipher = body.subarray(21 + idlen);
  const uaPub = ua.getPublicKey();
  const ikm = Buffer.from(crypto.hkdfSync('sha256', ua.computeSecret(asPub), auth, Buffer.concat([Buffer.from('WebPush: info\0'), uaPub, asPub]), 32));
  const cek = Buffer.from(crypto.hkdfSync('sha256', ikm, salt, Buffer.from('Content-Encoding: aes128gcm\0'), 16));
  const nonce = Buffer.from(crypto.hkdfSync('sha256', ikm, salt, Buffer.from('Content-Encoding: nonce\0'), 12));
  const d = crypto.createDecipheriv('aes-128-gcm', cek, nonce); d.setAuthTag(cipher.subarray(-16));
  let plain = Buffer.concat([d.update(cipher.subarray(0, -16)), d.final()]);
  let end = plain.length; while (end > 0 && plain[end - 1] === 0) end--;
  if (plain[end - 1] !== 2) throw new Error('délimiteur absent');
  return JSON.parse(plain.subarray(0, end - 1).toString('utf8'));
}

(async () => {
  const browser = await chromium.launch({ channel: 'chromium', args: ['--ignore-certificate-errors'] });      // « chromium » = navigateur complet en mode headless récent : permission de notification et service worker réels
  const errors = [];
  const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 900, height: 1000 } }); await ctx.grantPermissions(['notifications'], { origin: 'https://127.0.0.1' });
  const page = await ctx.newPage(); page.on('pageerror', (e) => errors.push(String(e)));
  await page.goto('https://127.0.0.1/connexion'); await page.fill('#login', 'adm'); await page.fill('#password', 'un-mot-de-passe-long'); await page.click('button'); await page.waitForURL('**/connexion/code');
  await page.fill('#code', totp('adm')); await page.click('button'); await page.waitForURL('https://127.0.0.1/');
  const post = (url, body) => page.evaluate(([u, b]) => fetch(u, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify(b) }).then(async (r) => [r.status, await r.json().catch(() => ({}))]), [url, body]);

  // ===== PWA : manifeste, icônes, service worker, aucun cache de données, hors ligne =====
  const man = await page.evaluate(() => fetch('/manifest.webmanifest').then(async (r) => ({ s: r.status, ct: r.headers.get('content-type'), j: await r.json() })));
  ok(man.s === 200 && /manifest\+json/.test(man.ct) && man.j.display === 'standalone' && man.j.start_url === '/' && man.j.icons.length >= 3, 'manifeste servi (application/manifest+json), mode « standalone »');
  const icons = await page.evaluate((list) => Promise.all(list.map((i) => fetch(i.src).then((r) => [r.status, r.headers.get('content-type')]))), man.j.icons);
  ok(icons.every((i) => i[0] === 200 && i[1] === 'image/png'), 'icônes du manifeste : toutes servies en PNG');
  const swh = await page.evaluate(() => fetch('/sw.js').then((r) => ({ s: r.status, cc: r.headers.get('cache-control'), ct: r.headers.get('content-type'), hsts: r.headers.get('strict-transport-security') })));
  ok(swh.s === 200 && /no-cache|max-age=0|no-store/.test(swh.cc || '') && /javascript/.test(swh.ct) && !!swh.hsts, 'service worker : jamais mis en cache par le navigateur, en-têtes de sécurité conservés : ' + swh.cc);
  const head = await page.evaluate(() => ({ man: !!document.querySelector('link[rel=manifest]'), theme: document.querySelector('meta[name=theme-color]') && document.querySelector('meta[name=theme-color]').content, apple: !!document.querySelector('link[rel=apple-touch-icon]') }));
  ok(head.man && head.theme === '#0e1217' && head.apple, 'pages : manifeste, couleur du thème, icône iOS');
  const reg = await page.evaluate(async () => { const r = await navigator.serviceWorker.ready; return { scope: r.scope, url: r.active && r.active.scriptURL }; });
  ok(reg.scope === 'https://127.0.0.1/' && reg.url.endsWith('/sw.js'), 'service worker enregistré sur tout le site : ' + reg.scope);
  for (const u of ['/', '/lecture', '/evenements', '/cameras', '/compte', '/notifications']) await page.goto('https://127.0.0.1' + u);
  await page.reload();
  const cached = await page.evaluate(async () => { const out = {}; for (const k of await caches.keys()) out[k] = (await (await caches.open(k)).keys()).map((r) => new URL(r.url).pathname); return out; });
  ok(JSON.stringify(cached) === '{"nvr-sw-1":["/offline.html"]}', 'après avoir parcouru les pages authentifiées : le cache ne contient QUE la page « hors ligne » : ' + JSON.stringify(cached));
  ok(await page.evaluate(() => !!navigator.serviceWorker.controller), 'le service worker contrôle les pages');
  await ctx.setOffline(true);
  await page.goto('https://127.0.0.1/evenements').catch(() => {});
  ok((await page.textContent('body')).includes('Connexion impossible') && !(await page.content()).includes('csrf-token'), 'hors ligne : page générique, sans donnée (jamais une page authentifiée en cache)');
  await ctx.setOffline(false);
  await page.goto('https://127.0.0.1/notifications');

  // ===== Aide d'installation / activation selon la plateforme =====
  const state = await ctx.storageState();
  const [ios, iosPage] = await (async () => { const c = await browser.newContext({ ...devices['iPhone 13'], ignoreHTTPSErrors: true, storageState: state }); return [c, await c.newPage()]; })();
  await iosPage.goto('https://127.0.0.1/notifications'); await iosPage.waitForFunction(() => document.getElementById('n_status').textContent !== 'Vérification…', null, { timeout: 10000 });
  ok(await iosPage.isVisible('#n_ios') && !(await iosPage.isVisible('#n_enable')) && /écran d'accueil/.test(await iosPage.textContent('#n_status')), 'iPhone (hors application installée) : guide « Sur l\'écran d\'accueil », activation masquée');
  await iosPage.screenshot({ path: W + '/notifs_ios.png' });
  const [and, andPage] = await (async () => { const c = await browser.newContext({ ...devices['Pixel 7'], ignoreHTTPSErrors: true, storageState: state }); await c.grantPermissions(['notifications'], { origin: 'https://127.0.0.1' }); return [c, await c.newPage()]; })();
  await andPage.goto('https://127.0.0.1/notifications'); await andPage.waitForFunction(() => document.getElementById('n_status').textContent !== 'Vérification…', null, { timeout: 10000 });
  const perm = await andPage.evaluate(() => Notification.permission);
  if (perm === 'denied') ok(/bloquées/.test(await andPage.textContent('#n_status')) && !(await andPage.isVisible('#n_ios')) && !(await andPage.isVisible('#n_enable')), 'Android, notifications bloquées dans le navigateur : explication claire, pas de guide iOS');
  else ok(!(await andPage.isVisible('#n_ios')) && await andPage.isVisible('#n_enable'), 'Android : bouton « Activer sur cet appareil » proposé, pas de guide iOS');
  // Activation réelle dans le navigateur de bureau de test (le service push de Google est injoignable : échec propre attendu)
  await page.goto('https://127.0.0.1/notifications'); await page.waitForFunction(() => document.getElementById('n_status').textContent !== 'Vérification…', null, { timeout: 10000 });
  ok(await page.isVisible('#n_enable') && !(await page.isVisible('#n_ios')), 'navigateur de bureau : bouton « Activer sur cet appareil » proposé');
  await page.click('#n_enable'); await page.waitForFunction(() => /impossible|refus|activées/i.test(document.getElementById('n_msg').textContent) || document.getElementById('n_status').textContent.includes('✔'), null, { timeout: 20000 }).catch(() => {});
  ok(/impossible|refus/i.test(await page.textContent('#n_msg')) || (await page.textContent('#n_status')).includes('✔'), 'activation réelle : ' + (((await page.textContent('#n_msg')) || (await page.textContent('#n_status'))).trim()) + ' (échec propre sans service push de Google ; l\'abonnement est simulé ci-dessous)');
  await andPage.screenshot({ path: W + '/notifs_android.png' });
  await ios.close(); await and.close();

  // ===== Abonnement (appareil simulé, clés réelles) =====
  const ua = crypto.createECDH('prime256v1'); ua.generateKeys(); const auth = crypto.randomBytes(16);
  const mkSub = (path) => ({ endpoint: 'https://push.test.local:8443/' + path, keys: { p256dh: b64u(ua.getPublicKey()), auth: b64u(auth) } });
  let sub = mkSub('push/e2e-1');
  ok((await post('/push/abonnement', { ...sub, endpoint: 'https://evil.example.com/x' }))[0] === 422, 'abonnement vers un service inconnu : refusé');
  ok((await post('/push/abonnement', sub))[0] === 200, 'appareil enregistré (clés P-256 réelles)');
  // renouvellement par le service worker (sans session ni cookie)
  const sub2 = mkSub('push/e2e-2');
  const bad = await page.evaluate(([old, s2]) => fetch('/push/renouveler', { method: 'POST', credentials: 'omit', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ old_endpoint: old.endpoint, old_auth: 'mauvais-secret-000', subscription: s2 }) }).then((r) => r.status), [sub, sub2]);
  const good = await page.evaluate(([old, s2]) => fetch('/push/renouveler', { method: 'POST', credentials: 'omit', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ old_endpoint: old.endpoint, old_auth: old.keys.auth, subscription: s2 }) }).then((r) => r.status), [sub, sub2]);
  ok(bad === 404 && good === 200, 'renouvellement d\'abonnement (pushsubscriptionchange) : refusé sans le secret, accepté avec (' + bad + ' / ' + good + ')');
  sub = sub2;

  // ===== Événements réels → notifications =====
  await post('/cameras/1/enregistrement', { mode: 'continuous', audio: false });
  ok((await post('/cameras/1/detection', { enabled: true, sensitivity: 6, pre_s: 5, post_s: 6, zones: [], masks: [] }))[0] === 200, 'détection activée sur la caméra 1');
  const t0 = Date.now();
  ok(await waitPushes(1, 120000), 'un événement détecté déclenche un envoi Web Push vers le service de notification');
  const first = pushes()[0];
  const h = first.headers;
  ok(first.path === '/push/e2e-2' && h['content-encoding'] === 'aes128gcm' && h.ttl === '300' && h.urgency === 'high' && h.topic === 'cam-1' && /^vapid t=/.test(h.authorization), 'envoi : bon abonnement, aes128gcm, TTL, urgence, sujet, jeton VAPID');
  const msg = decrypt(first.body_b64, ua, auth);
  ok(msg.title === 'Entrée' && /^Mouvement détecté · \d\d:\d\d$/.test(msg.body) && msg.tag === 'cam-1' && /^\/lecture\?camera=1&t=/.test(msg.url) && !msg.image, 'contenu DÉCHIFFRÉ par l\'abonné : ' + JSON.stringify({ title: msg.title, body: msg.body, url: msg.url.slice(0, 50) }));
  ok(!Buffer.from(first.body_b64, 'base64').toString('latin1').includes('Entrée'), 'le service de notification ne voit que du chiffré');

  // le message traverse le VRAI service worker
  const cdp = await ctx.newCDPSession(page); let regId = null;
  cdp.on('ServiceWorker.workerRegistrationUpdated', (e) => { for (const r of e.registrations) if (r.scopeURL === 'https://127.0.0.1/') regId = r.registrationId; });
  await cdp.send('ServiceWorker.enable'); for (let i = 0; i < 20 && !regId; i++) await sleep(250);
  await page.evaluate(async () => { for (const n of await (await navigator.serviceWorker.ready).getNotifications()) n.close(); });
  await cdp.send('ServiceWorker.deliverPushMessage', { origin: 'https://127.0.0.1', registrationId: regId, data: JSON.stringify(msg) });
  let shown = []; for (let i = 0; i < 20 && !shown.length; i++) { await sleep(300); shown = await page.evaluate(async () => (await (await navigator.serviceWorker.ready).getNotifications()).map((n) => ({ title: n.title, body: n.body, tag: n.tag, url: n.data && n.data.url, icon: new URL(n.icon).pathname, badge: new URL(n.badge).pathname }))); }
  ok(shown.length === 1 && shown[0].title === 'Entrée' && shown[0].body === msg.body && shown[0].tag === 'cam-1' && shown[0].url === msg.url && shown[0].icon === '/icons/icon-192.png', 'service worker réel : notification affichée (titre, texte, étiquette, icône, lien) : ' + JSON.stringify(shown[0]));

  // lien de la notification → relecture à l'instant de l'événement ; session absente → connexion puis retour sur le lien
  await page.goto('https://127.0.0.1' + msg.url);
  await page.waitForFunction(() => window.NvrPlayback && window.NvrPlayback.state.ready, null, { timeout: 20000 });
  const tq = new URL('https://127.0.0.1' + msg.url).searchParams.get('t'); const target = Date.parse(tq);
  const stt = await page.evaluate(() => window.NvrPlayback.state);
  ok(Math.abs(stt.cur - target) < 30000 && stt.segs > 0 && !(await page.url()).includes('/connexion'), 'clic sur la notification : la relecture s\'ouvre à l\'instant de l\'événement (écart ' + Math.round((stt.cur - target) / 1000) + ' s)');
  const anon = await browser.newContext({ ignoreHTTPSErrors: true }); const ap = await anon.newPage();
  await ap.goto('https://127.0.0.1' + msg.url);
  ok(ap.url().includes('/connexion'), 'sans session : la connexion est demandée');
  await ap.fill('#login', 'vue'); await ap.fill('#password', 'un-mot-de-passe-long'); await ap.click('button'); await ap.waitForURL('**/connexion/code');
  await ap.fill('#code', totp('vue')); await ap.click('button');
  await ap.waitForURL('**/lecture**', { timeout: 15000 }).catch(() => {});
  ok(ap.url().includes('/lecture?camera=1&t='), 'après connexion : retour direct sur le lien de la notification');
  await anon.close();

  // ===== Regroupement anti-rafale : une alerte, puis UN résumé =====
  ok(await waitPushes(2, 260000), 'fin de fenêtre (120 s en essai) : un résumé des détections suivantes est envoyé');
  const second = decrypt(pushes()[1].body_b64, ua, auth);
  ok(/^\d+ autres? détections? sur cette caméra$/.test(second.body) && second.tag === msg.tag && pushes()[1].headers.topic === 'cam-1', 'résumé : « ' + second.body + ' », même étiquette (remplace l\'alerte précédente)');
  await sleep(3000);
  const evCount = (await page.evaluate(() => fetch('/evenements/liste').then((r) => r.json()).then((j) => j.events.length)));
  ok(pushes().length <= 3 && evCount >= 5, 'des détections en rafale = alerte + résumé (+ nouvelle alerte une fois la fenêtre close), pas une notification par détection (' + pushes().length + ' envois pour ' + evCount + ' événements)');

  // ===== Pause temporaire =====
  await page.goto('https://127.0.0.1/notifications');
  await page.click('.n-pause[data-for="1h"]'); await page.waitForFunction(() => /En pause jusqu/.test(document.getElementById('n_pause').textContent), null, { timeout: 5000 });
  const nPause = pushes().length; await sleep(50000);       // (un envoi déjà parti avant la pause ne compte pas : on mesure à partir d'ici)
  ok(pushes().length === nPause, 'pause d\'une heure : aucune notification pendant que des événements continuent (' + nPause + ' → ' + pushes().length + ')');
  await page.reload();
  ok((await page.textContent('#n_log')).includes('en pause'), 'le journal indique « en pause »');

  // ===== Image (option), URL signée =====
  await page.click('.n-pause[data-for="cancel"]'); await sleep(500);
  await page.check('#n_img'); await page.click('#n_save'); await page.waitForFunction(() => /enregistrées/.test(document.getElementById('n_smsg').textContent), null, { timeout: 5000 });
  const nImg = pushes().length;
  ok(await waitPushes(nImg + 1, 120000), 'sans pause, avec image : nouvelle notification');
  const withImg = decrypt(pushes()[nImg].body_b64, ua, auth);
  ok(/^\/notif\/image\/\d+\?.*expires=\d+.*signature=[a-f0-9]{64}/.test(withImg.image || ''), 'l\'image est une URL signée de courte durée (relative) : ' + (withImg.image || '').slice(0, 60) + '…');
  const noSession = await request.newContext({ ignoreHTTPSErrors: true, baseURL: 'https://127.0.0.1' });
  const imgOk = await noSession.get(withImg.image);
  ok(imgOk.status() === 200 && imgOk.headers()['content-type'] === 'image/jpeg' && /no-store/.test(imgOk.headers()['cache-control']) && (await imgOk.body())[0] === 0xff, 'image servie SANS session grâce à la signature (JPEG, jamais en cache)');
  ok((await noSession.get(withImg.image.replace(/signature=[a-f0-9]+/, 'signature=' + '0'.repeat(64)))).status() === 403, 'signature falsifiée : refusée');
  ok((await noSession.get(withImg.image.replace(/(notif\/image\/)\d+/, '$1999999'))).status() === 403, 'autre événement avec la même signature : refusé');
  ok((await noSession.get(withImg.image.split('?')[0])).status() === 403, 'URL non signée : refusée');
  await noSession.dispose();

  // ===== Mode Maison / Absent =====
  await page.goto('https://127.0.0.1/modes');
  const card = page.locator('.camcard[data-cam="1"]');
  await card.locator('select[data-mode=away][data-key=notify]').selectOption('false');
  await card.locator('.js-save').click(); await page.waitForFunction(() => /Enregistré/.test(document.querySelector('.camcard[data-cam="1"]').textContent), null, { timeout: 5000 });
  await card.locator('select[data-mode=away][data-key=record]').selectOption('off');
  await card.locator('select[data-mode=away][data-key=detect]').selectOption('false');
  await card.locator('.js-save').click(); await sleep(800);
  await page.goto('https://127.0.0.1/');
  ok(await page.isVisible('#hm_home') && (await page.textContent('#hm_state')) === 'Maison', 'direct : bascule Maison / Absent visible, mode actuel « Maison »');
  await page.click('#hm_away'); await page.waitForFunction(() => document.getElementById('hm_state').textContent === 'Absent', null, { timeout: 8000 });
  await sleep(3000);
  const rec = await page.evaluate(() => fetch('/stockage/etat').then((r) => r.json()));
  ok(rec.modes['1'] === 'off' && !rec.cameras['1'], 'mode Absent : l\'enregistrement de la caméra 1 est coupé par son profil (mode effectif « off »)');
  const nAway = pushes().length; await sleep(40000);
  ok(pushes().length === nAway, 'mode Absent : plus aucune notification de cette caméra (profil « notifications coupées »)');
  await page.click('#hm_home'); await page.waitForFunction(() => document.getElementById('hm_state').textContent === 'Maison', null, { timeout: 8000 });
  await sleep(3000);
  const rec2 = await page.evaluate(() => fetch('/stockage/etat').then((r) => r.json()));
  ok(rec2.modes['1'] === 'continuous' && rec2.cameras['1'], 'retour au mode Maison : l\'enregistrement reprend');
  ok(await waitPushes(nAway + 1, 120000), 'mode Maison : les notifications reprennent');

  // ===== Désabonnement =====
  await page.goto('https://127.0.0.1/notifications');
  ok((await page.locator('.ndevice').count()) >= 1, 'page Notifications : l\'appareil est listé');
  await page.locator('.ndevice .js-rm').first().click(); await page.waitForFunction(() => document.querySelectorAll('.ndevice').length === 0, null, { timeout: 5000 });
  const nGone = pushes().length; await sleep(25000);
  ok(pushes().length === nGone, 'appareil retiré : plus aucun envoi vers lui');

  ok(errors.length === 0, 'aucune erreur JavaScript' + (errors.length ? ' : ' + errors.join(' | ') : ''));
  await browser.close();
  console.log(failed ? `${failed} échec(s)` : 'Tout est vert');
  process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
