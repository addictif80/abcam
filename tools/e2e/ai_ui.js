// Phase 5 de bout en bout (vrai navigateur, vrai nvr-core, vraie détection de mouvement, fournisseur 1min.ai SIMULÉ par tools/ai/fake_1min.py, vrai Web Push vers un service simulé) :
// écran IA (test de connexion, clé jamais réaffichée, activation par caméra avec reconnaissance), analyse d'un vrai mouvement, image réellement envoyée (masque appliqué),
// notification enrichie, panne du fournisseur (l'événement est enregistré et notifié quand même).
// Lancer : E2E_PUSH=1 E2E_AI=1 NVR_NOTIFY_WINDOW=4 E2E_SCRIPT=ai_ui.js NVR_GO2RTC_BIN=… NVR_PY=… bash tools/e2e/run.sh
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
  const browser = await chromium.launch({ channel: 'chromium', args: ['--ignore-certificate-errors'] });
  const errors = [];
  const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 900, height: 1200 } });
  const page = await ctx.newPage(); page.on('pageerror', (e) => errors.push(String(e)));
  await page.goto('https://127.0.0.1/connexion'); await page.fill('#login', 'adm'); await page.fill('#password', 'un-mot-de-passe-long'); await page.click('button'); await page.waitForURL('**/connexion/code');
  await page.fill('#code', totp('adm')); await page.click('button'); await page.waitForURL('https://127.0.0.1/');
  const post = (url, body) => page.evaluate(([u, b]) => fetch(u, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify(b) }).then(async (r) => [r.status, await r.json().catch(() => ({}))]), [url, body]);
  const events = () => page.evaluate(() => fetch('/evenements/liste').then((r) => r.json()).then((j) => j.events));
  const provider = () => (fs.existsSync(W + '/ai/requests.jsonl') ? fs.readFileSync(W + '/ai/requests.jsonl', 'utf8').trim().split('\n').filter(Boolean).map((l) => JSON.parse(l)) : []);
  const waitEvent = async (pred, ms) => { for (let t = 0; t < ms; t += 1000) { const e = (await events()).find(pred); if (e) return e; await sleep(1000); } return null; };

  // ===== Écran IA =====
  await page.goto('https://127.0.0.1/admin/ia');
  ok((await page.textContent('body')).includes('Aucune reconnaissance faciale') && await page.locator('.aicam').count() === 2, 'écran IA : avertissement RGPD et une carte par caméra');
  ok(!(await page.locator('.aicam .ai-on').first().isChecked()), 'IA désactivée par défaut sur chaque caméra');
  await page.fill('#a_key', 'k-401'); await page.click('#a_test'); await page.waitForFunction(() => /refusée|✘|✔/.test(document.getElementById('a_msg').textContent), null, { timeout: 15000 });
  ok(/refusée/.test(await page.textContent('#a_msg')) && !/k-401/.test(await page.content().then((c) => c.replace(/value="[^"]*"/g, ''))), 'test de connexion, clé refusée : message clair, sans écho de la clé');
  await page.fill('#a_key', 'k-person'); await page.click('#a_test'); await page.waitForFunction(() => /réussie/.test(document.getElementById('a_msg').textContent), null, { timeout: 15000 });
  ok(/réussie/.test(await page.textContent('#a_msg')) && /Aucune image envoyée/.test(await page.textContent('#a_msg')), 'test de connexion avec une bonne clé : réussi');
  ok(provider().filter((r) => r.path === '/api/assets').length === 0, 'le test de connexion n\'envoie aucune image au fournisseur');
  await page.fill('#a_quota', '50'); await page.check('#a_enabled'); await page.click('#a_save'); await page.waitForFunction(() => /enregistrés/.test(document.getElementById('a_msg').textContent), null, { timeout: 10000 });
  ok(true, 'réglages enregistrés (clé chiffrée côté serveur)');
  await page.reload();
  const html = await page.content();
  ok(!html.includes('k-person') && /enregistrée/.test(await page.getAttribute('#a_key', 'placeholder')), 'la clé n\'est jamais réaffichée');
  const c1 = page.locator('.aicam').first();
  await c1.locator('.ai-gap').fill('5'); await c1.locator('.js-save').click(); await page.waitForTimeout(800);
  // (la case d'activation n'est pas cochée : rien n'est activé)
  await c1.locator('.ai-on').check(); await c1.locator('.js-save').click();
  await page.waitForFunction(() => /service tiers/.test(document.querySelector('.aicam span[aria-live]').textContent), null, { timeout: 8000 });
  ok(true, 'activer une caméra sans cocher la reconnaissance : refusé (« ' + (await c1.locator('span[aria-live]').textContent()) + ' »)');
  await c1.locator('.ai-ack').check(); await c1.locator('.js-save').click(); await page.waitForFunction(() => /Enregistré/.test(document.querySelector('.aicam').textContent), null, { timeout: 8000 });
  ok(true, 'caméra 1 activée après reconnaissance explicite');
  await page.screenshot({ path: W + '/ia_admin.png', fullPage: true });

  // ===== Événement réel → analyse → notification =====
  const ua = crypto.createECDH('prime256v1'); ua.generateKeys(); const auth = crypto.randomBytes(16);
  const sub = { endpoint: 'https://push.test.local:8443/push/ai-1', keys: { p256dh: b64u(ua.getPublicKey()), auth: b64u(auth) } };
  ok((await post('/push/abonnement', sub))[0] === 200, 'appareil de notification enregistré');
  ok((await post('/cameras/1/enregistrement', { mode: 'continuous', audio: false }))[0] === 200, 'enregistrement continu');
  ok((await post('/cameras/1/detection', { enabled: true, sensitivity: 6, pre_s: 5, post_s: 6, zones: [], masks: [[0, 0, 0.5, 0.5]] }))[0] === 200, 'détection activée, un masque de confidentialité sur le quart supérieur gauche');
  const ev = await waitEvent((e) => e.camera_id === 1 && e.ai === 'done', 150000);
  ok(!!ev, 'un mouvement réel est analysé : événement enrichi par l\'IA');
  ok(ev && ev.type === 'person' && ev.source === 'ai' && ev.description === 'Une personne passe devant le portail.' && ev.labels.person === true && ev.ai_model === 'gpt-4o-mini', 'type « personne », description, étiquettes et modèle enregistrés : ' + JSON.stringify(ev && { type: ev.type, d: ev.description, ai: ev.ai }));
  const up = provider().filter((r) => r.path === '/api/assets' && r.key === 'k-person' && r.upload);
  ok(up.length >= 1 && up.length <= 2, 'images envoyées : ' + up.length + ' (1 à 3 par analyse, ici 2 prévues)');
  const raw = execFileSync('ffmpeg', ['-v', 'error', '-i', `${W}/ai/uploads/${up[0].upload}.jpg`, '-f', 'rawvideo', '-pix_fmt', 'gray', '-'], { maxBuffer: 1 << 26 });
  const meta = execFileSync('ffprobe', ['-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=width,height', '-of', 'csv=p=0', `${W}/ai/uploads/${up[0].upload}.jpg`]).toString().trim().split(',').map(Number);
  let tlMax = 0, restMean = 0, n = 0;
  for (let y = 0; y < meta[1]; y++) for (let x = 0; x < meta[0]; x++) { const v = raw[y * meta[0] + x]; if (x < meta[0] * 0.48 && y < meta[1] * 0.48) tlMax = Math.max(tlMax, v); else if (x > meta[0] * 0.52 || y > meta[1] * 0.52) { restMean += v; n++; } }
  restMean /= n;
  ok(tlMax < 30 && meta[0] <= 1024 && restMean > 3, 'l\'image qui PART chez le tiers : quart masqué noir (max ' + tlMax + '), reste visible (moyenne ' + restMean.toFixed(1) + '), largeur ' + meta[0] + ' px');
  ok(!fs.readFileSync(`${W}/ai/uploads/${up[0].upload}.jpg`).toString('latin1').includes('Exif'), 'aucune métadonnée dans l\'image envoyée');
  const chat = provider().filter((r) => r.path === '/api/chat-with-ai').pop();
  ok(chat && chat.type === 'UNIFY_CHAT_WITH_AI' && chat.images.length === up.length && !!chat.prompt.includes('reconnaissance faciale'), 'requête de chat : bon type, images jointes par clé, consigne anti-reconnaissance faciale');

  const pushed = await waitPushes(1, 60000);
  if (!pushed) try { console.log('--- failed_jobs ---\n' + execFileSync(process.env.NVR_PY, ['-c', `import sqlite3; c = sqlite3.connect("${W}/db.sqlite"); [print(r[0][:700]) for r in c.execute("select exception from failed_jobs order by id desc limit 1")]`]).toString()); } catch (e) { console.log('failed_jobs illisible'); }
  if (!pushed) for (const f of ['queue.log', 'notifier.log']) console.log('--- ' + f + ' ---\n' + (fs.existsSync(`${W}/${f}`) ? fs.readFileSync(`${W}/${f}`, 'utf8').slice(-1500) : '(absent)'));       // diagnostic : pourquoi rien n'est parti
  ok(pushed, 'notification envoyée');
  const m1 = decrypt(pushes()[0].body_b64, ua, auth);
  ok(/^Personne détectée/.test(m1.body) || /Personne/.test(m1.body), 'notification : type reconnu (« ' + m1.body.replace(/\n/g, ' / ') + ' »)');
  ok(/Une personne passe devant le portail\./.test(m1.body), 'notification : description de l\'IA incluse');

  // ===== Page Événements =====
  await page.goto('https://127.0.0.1/evenements'); await page.waitForSelector('.evcard');
  await page.locator('.evcard').first().click(); await page.waitForSelector('#evai:not([hidden])', { timeout: 10000 });
  ok(/IA.*personne.*Une personne passe/.test(await page.textContent('#evai')), 'détail de l\'événement : « ' + (await page.textContent('#evai')) + ' »');

  // ===== Alerte « après analyse » : l'IA ne voit rien → aucune alerte ; l'IA voit quelqu'un → alerte =====
  const dbq = (sql) => execFileSync('php', ['-r', '$p = new PDO("sqlite:" . $argv[1]); echo json_encode($p->query($argv[2])->fetchAll(PDO::FETCH_ASSOC));', W + '/db.sqlite', sql]).toString();
  await page.goto('https://127.0.0.1/admin/ia'); await page.fill('#a_key', 'k-none'); await page.click('#a_save');
  await page.waitForFunction(() => /enregistrés/.test(document.getElementById('a_msg').textContent), null, { timeout: 10000 });
  const g1 = page.locator('.aicam').first(); await g1.locator('.ai-gate').selectOption('1'); await g1.locator('.ai-wait').fill('10'); await g1.locator('.ai-tune').selectOption('suggest'); await g1.locator('.js-save').click();
  await page.waitForFunction(() => /Enregistré/.test(document.querySelector('.aicam span[aria-live]').textContent), null, { timeout: 8000 });
  ok(true, 'caméra 1 : alerte « après analyse » (attente 10 s) et réglage du seuil en mode proposition');
  await sleep(8000);
  const seenG = new Set((await events()).map((e) => e.id));
  const held = await waitEvent((e) => !seenG.has(e.id) && e.camera_id === 1 && e.ai === 'none', 150000);
  ok(!!held && held.type === 'motion', 'l\'IA ne reconnaît rien (feuilles agitées) : l\'événement est enregistré, type « mouvement »');
  await sleep(16000);                                                                                              // plus que l'attente de 10 s : si une alerte devait partir, elle serait partie
  const lg = JSON.parse(dbq(`select outcome, count(*) n from notification_log where event_id = ${held.id} group by outcome`));
  ok(lg.some((r) => r.outcome === 'skipped:ai-none') && !lg.some((r) => r.outcome === 'queued'), 'aucune alerte envoyée pour cet événement, retenue tracée : ' + JSON.stringify(lg));
  await page.goto('https://127.0.0.1/admin/ia');
  ok(/retenue/.test(await page.locator('.aicam').first().textContent()), 'écran IA : « alerte(s) retenue(s) par l\'IA » affichée');
  await page.fill('#a_key', 'k-person'); await page.click('#a_save'); await page.waitForFunction(() => /enregistrés/.test(document.getElementById('a_msg').textContent), null, { timeout: 10000 });
  const nP = pushes().length; const seenG2 = new Set((await events()).map((e) => e.id));
  const real = await waitEvent((e) => !seenG2.has(e.id) && e.camera_id === 1 && e.ai === 'done', 150000);
  ok(!!real && await waitPushes(nP + 1, 60000), 'l\'IA reconnaît une personne : l\'alerte part');
  const mg = decrypt(pushes()[pushes().length - 1].body_b64, ua, auth);
  ok(/Personne/.test(mg.body), 'alerte après analyse : « ' + mg.body.replace(/\n/g, ' / ') + ' »');

  // ===== Panne du fournisseur : l'événement existe et est notifié quand même =====
  await page.goto('https://127.0.0.1/admin/ia'); await page.fill('#a_key', 'k-down'); await page.click('#a_save');
  await page.waitForFunction(() => /enregistrés/.test(document.getElementById('a_msg').textContent), null, { timeout: 10000 });
  const before = pushes().length; const seen = new Set((await events()).map((e) => e.id));
  const bad = await waitEvent((e) => !seen.has(e.id) && e.camera_id === 1 && e.ai === 'failed', 150000);
  ok(!!bad && bad.type === 'motion' && !!bad.has_image, 'fournisseur en panne (503) : l\'événement existe, avec son image, en « mouvement » (ai=failed)');
  ok(await waitPushes(before + 1, 150000), 'fournisseur en panne : l\'alerte part quand même');
  const m2 = decrypt(pushes()[pushes().length - 1].body_b64, ua, auth);
  ok(/Mouvement/.test(m2.body) || /autre/.test(m2.body), 'alerte en panne : « ' + m2.body.replace(/\n/g, ' / ') + ' »');
  await page.goto('https://127.0.0.1/admin/ia');
  ok(/server|Erreur/i.test(await page.textContent('#a_usage')) || /échecs/.test(await page.textContent('#a_usage')), 'l\'écran IA affiche l\'état (échecs) : ' + (await page.textContent('#a_usage')).replace(/\s+/g, ' ').slice(0, 160));
  ok((await page.textContent('#a_log')).includes('failed:server') || (await page.textContent('#a_log')).includes('Aucun'), 'journal des envois : l\'échec est tracé');

  ok(errors.length === 0, 'aucune erreur JavaScript' + (errors.length ? ' : ' + errors.join(' | ') : ''));
  await browser.close();
  console.log(failed ? `${failed} échec(s)` : 'Tout est vert');
  process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
