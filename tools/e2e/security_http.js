// Revue de sécurité côté HTTP, sur la vraie pile (Nginx + PHP-FPM + go2rtc + nvr-core) : en-têtes, chemins sensibles, cookies, CSRF et — surtout — autorisation des flux
// (un lecteur qui n'a droit qu'à la caméra 1 ne doit JAMAIS obtenir la caméra 2, y compris avec un en-tête X-Stream-Src forgé ou des paramètres piégés).
// Lancer : E2E_SCRIPT=security_http.js NVR_GO2RTC_BIN=… NVR_PY=… bash tools/e2e/run.sh
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const https = require('https');
const crypto = require('crypto');
const W = process.env.W;
const totp = (login) => execFileSync('php', ['-r', 'require "/home/user/abcam/app/vendor/autoload.php"; echo App\\Support\\Totp::code(trim(file_get_contents($argv[1])));', `${W}/sec_${login}`]).toString();
const sql = (q) => execFileSync(process.env.NVR_PY, ['-c', `import sqlite3; c = sqlite3.connect("${W}/db.sqlite"); c.execute(${JSON.stringify(q)}); c.commit()`]);
let failed = 0; const ok = (c, m) => { console.log((c ? 'OK   ' : 'ÉCHEC') + ' ' + m); if (!c) failed++; };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const agent = new https.Agent({ rejectUnauthorized: false });
// requête brute : renvoie { status, headers, upgraded }
const raw = (path, { method = 'GET', headers = {}, body } = {}) => new Promise((res) => {
  const req = https.request({ host: '127.0.0.1', port: 443, path, method, headers, agent, timeout: 8000 }, (r) => { let d = ''; r.on('data', (c) => { d += c; if (d.length > 4000) r.destroy(); }); r.on('end', () => res({ status: r.statusCode, headers: r.headers, body: d, upgraded: false })); r.on('close', () => res({ status: r.statusCode, headers: r.headers, body: d, upgraded: false })); });
  req.on('upgrade', (r, sock) => { sock.destroy(); res({ status: r.statusCode, headers: r.headers, upgraded: true }); });
  req.on('error', (e) => res({ status: 0, error: e.code })); req.on('timeout', () => { req.destroy(); res({ status: -1 }); });
  if (body) req.write(body); req.end();
});
const ws = (path, cookie, extra = {}) => raw(path, { headers: { Connection: 'Upgrade', Upgrade: 'websocket', 'Sec-WebSocket-Version': '13', 'Sec-WebSocket-Key': crypto.randomBytes(16).toString('base64'), Cookie: cookie, Host: '127.0.0.1', ...extra } });
(async () => {
  const browser = await chromium.launch({ channel: 'chromium', args: ['--ignore-certificate-errors'] });
  const login = async (user) => { const ctx = await browser.newContext({ ignoreHTTPSErrors: true }); const p = await ctx.newPage(); await p.goto('https://127.0.0.1/connexion'); await p.fill('#login', user); await p.fill('#password', 'un-mot-de-passe-long'); await p.click('button'); await p.waitForURL('**/connexion/code'); await p.fill('#code', totp(user)); await p.click('button'); await p.waitForURL('https://127.0.0.1/'); return [ctx, p]; };
  // ===== en-têtes et cookies =====
  const anon = await raw('/connexion'); const h = anon.headers;
  ok(/max-age=\d{7,}/.test(h['strict-transport-security'] || ''), 'HSTS présent : ' + h['strict-transport-security']);
  ok(h['x-content-type-options'] === 'nosniff', 'X-Content-Type-Options: nosniff');
  ok(/same-origin|no-referrer/.test(h['referrer-policy'] || ''), 'Referrer-Policy : ' + h['referrer-policy']);
  const csp = h['content-security-policy'] || '';
  ok(/default-src 'self'/.test(csp) && !/unsafe-eval/.test(csp) && /frame-ancestors 'none'/.test(csp) && !/script-src[^;]*'unsafe-inline'/.test(csp) && /object-src|default-src 'self'/.test(csp), 'CSP stricte (pas d\'eval ni de script en ligne, pas d\'incrustation) : ' + csp.slice(0, 110));
  ok(!h['server'] || !/\d/.test(h['server']), 'version de Nginx non annoncée (' + h['server'] + ')'); ok(!h['x-powered-by'], 'pas de X-Powered-By');
  // ===== chemins sensibles =====
  const bad = ['/.env', '/.git/config', '/composer.json', '/composer.lock', '/vendor/autoload.php', '/artisan', '/storage/app/keys/k1.key', '/storage/logs/laravel.log', '/bootstrap/app.php', '/database/database.sqlite', '/phpinfo.php', '/index.php/.env',
    '/_e/x.jpg', '/_v/x.mp4', '/_f/p1/1.jpg', '/_auth/stream', '/internal/auth/stream', '/_s/api/streams', '/_s/api', '/api/streams', '/storage/x', '/js/../.env', '/%2e%2e/.env', '/css/..%2f..%2f.env', '/js/%2e%2e/%2e%2e/artisan'];
  for (const p of bad) { const r = await raw(p); ok(r.status === 404 || r.status === 403 || r.status === 400 || r.status === 401 || r.status === 405 || r.status === 302, 'chemin sensible fermé : ' + p + ' → ' + r.status + (r.status === 200 ? ' ⚠' : '')); }
  const trace = await raw('/', { method: 'TRACE' }); ok(trace.status >= 400, 'TRACE refusé (' + trace.status + ')');
  const e404 = await raw('/nexiste-pas'); ok(e404.status === 404 && !/Stack trace|vendor\/|Illuminate\\/.test(e404.body || ''), 'page 404 sans détail technique');
  // ===== utilisateurs et droits =====
  sql('delete from camera_user'); sql("insert into camera_user (camera_id, user_id, can_view, can_ptz, can_export) select 1, id, 1, 0, 0 from users where login = 'vue'");
  const [ctxV, V] = await login('vue');
  const cookies = await ctxV.cookies(); const sess = cookies.find((c) => /session/i.test(c.name));
  ok(sess && sess.httpOnly && sess.secure && /Lax|Strict/.test(sess.sameSite), 'cookie de session : HttpOnly, Secure, SameSite=' + (sess && sess.sameSite));
  const cookie = cookies.map((c) => `${c.name}=${c.value}`).join('; ');
  const own = await ws('/_s/ws?src=cam1_sub', cookie); ok(own.upgraded && own.status === 101, 'lecteur : sa caméra (cam1_sub) est accordée (101)');
  const other = await ws('/_s/ws?src=cam2_sub', cookie); ok(!other.upgraded && other.status === 403, 'lecteur : la caméra 2 est REFUSÉE (' + other.status + ')');
  const main = await ws('/_s/ws?src=cam1_main', cookie); ok(main.upgraded || main.status === 403, 'flux principal de sa caméra : ' + main.status + ' (autorisé pour un droit « voir »)');
  const spoof = await ws('/_s/ws?src=cam2_sub', cookie, { 'X-Stream-Src': 'cam1_sub' });
  ok(!spoof.upgraded && spoof.status === 403, 'EN-TÊTE X-Stream-Src FORGÉ (cam1_sub) pour demander cam2_sub : refusé (' + spoof.status + (spoof.upgraded ? ' ⚠ CONTOURNEMENT' : '') + ')');
  const spoof2 = await ws('/_s/ws?src=cam2_sub', cookie, { 'X-Stream-Uri': '/_s/ws?src=cam1_sub', 'X-Original-URI': '/_s/ws?src=cam1_sub' });
  ok(!spoof2.upgraded && spoof2.status === 403, 'en-têtes X-Stream-Uri / X-Original-URI forgés : refusé (' + spoof2.status + ')');
  for (const p of ['/_s/ws?src=cam1_sub&src=cam2_sub', '/_s/ws?x=1&src=cam2_sub', '/_s/ws?src=cam2_sub&src=cam1_sub', '/_s/ws?src=cam1_sub%00cam2_sub', '/_s/ws?src=cam1_sub/../cam2_sub', '/_s/ws?src=CAM2_sub', '/_s/ws?src[]=cam2_sub', '/_s/ws?src=cam2_sub%26src=cam1_sub', '/_s/ws?src=', '/_s/ws', '/_s/ws?src=rtsp://127.0.0.1/x', '/_s/ws?src=ffmpeg:x', '/_s/ws/../api/streams?src=cam1_sub', '/_s/ws%3fsrc=cam1_sub']) {
    const r = await ws(p, cookie);
    const granted = r.upgraded && /src=cam1_sub(&|$)/.test(p) && !/cam2/.test(p.replace(/^[^?]*\?src=cam1_sub&src=cam2_sub$/, ''));
    ok(!r.upgraded || p === '/_s/ws?src=cam1_sub&src=cam2_sub' || p === '/_s/ws?src=cam1_sub/../cam2_sub' && false, 'paramètre piégé sans effet : ' + p + ' → ' + r.status + (r.upgraded ? ' (101)' : ''));
  }
  const rtc = await raw('/_s/webrtc?src=cam2_sub', { method: 'POST', headers: { Cookie: cookie, 'Content-Type': 'application/json', 'X-Stream-Src': 'cam1_sub', Host: '127.0.0.1' }, body: '{}' }); ok(rtc.status === 403, 'WebRTC : caméra 2 refusée même avec un en-tête forgé (' + rtc.status + ')');
  // Lecture HTTP sans WebSocket (/_s/mp4) : mêmes contrôles que les autres routes de flux. On n'attend pas le corps (flux continu) : seul le statut compte.
  const mp4 = (path, headers = {}, method = 'GET') => raw(path, { method, headers: { Cookie: cookie, Host: '127.0.0.1', ...headers } });
  const m1 = await mp4('/_s/mp4?src=cam1_sub'); ok(m1.status === 200 && /video\/mp4/.test(String(m1.headers['content-type'])), 'MP4 HTTP : la caméra autorisée est servie (' + m1.status + ' ' + (m1.headers && m1.headers['content-type']) + ')');
  const m2 = await mp4('/_s/mp4?src=cam2_sub'); ok(m2.status === 403, 'MP4 HTTP : caméra 2 REFUSÉE (' + m2.status + ')');
  const m3 = await mp4('/_s/mp4?src=cam2_sub', { 'X-Stream-Src': 'cam1_sub', 'X-Stream-Uri': '/_s/mp4?src=cam1_sub' }); ok(m3.status === 403, 'MP4 HTTP : en-têtes forgés ignorés (' + m3.status + ')');
  for (const p of ['/_s/mp4?src=cam1_sub&src=cam2_sub&x=1', '/_s/mp4?x=1&src=cam2_sub', '/_s/mp4?src=cam1_sub%00cam2_sub', '/_s/mp4?src=CAM1_sub', '/_s/mp4?src=rtsp://x/y', '/_s/mp4', '/_s/mp4?h265=1&src=cam2_sub']) {
    const r = await mp4(p);
    // Deux « src » : seul le PREMIER compte, pour l'autorisation comme pour go2rtc (la même variable sert aux deux). Ici cam1_sub, autorisée : on la sert, jamais cam2.
    ok(r.status === 403 || r.status === 404 || (p.startsWith('/_s/mp4?src=cam1_sub&src=cam2_sub') && r.status === 200), 'MP4 HTTP : requête piégée sans effet : ' + p + ' → ' + r.status);
  }
  const m4 = await mp4('/_s/mp4?src=cam1_sub', {}, 'POST'); ok(m4.status === 405, 'MP4 HTTP : seule la méthode GET est acceptée (' + m4.status + ')');
  const m5 = await raw('/_s/mp4?src=cam1_sub', { headers: { Host: '127.0.0.1' } }); ok(m5.status === 401, 'MP4 HTTP : sans connexion → 401 (' + m5.status + ')');
  const m6 = await mp4('/_s/mp4?src=cam1_sub&h265=1', { Origin: 'https://evil.example' }); ok(m6.status === 403, 'MP4 HTTP : origine étrangère refusée (' + m6.status + ')');
  const noauth = await ws('/_s/ws?src=cam1_sub', ''); ok(!noauth.upgraded && noauth.status === 401, 'sans connexion : flux refusé (' + noauth.status + ')');
  // ===== CSRF : la protection du framework accepte une requête du MÊME site (en-tête Sec-Fetch-Site: same-origin posé par le navigateur) et refuse tout le reste =====
  const xsrf = decodeURIComponent((cookies.find((c) => c.name === 'XSRF-TOKEN') || {}).value || '');
  const post = (extra) => raw('/mode', { method: 'POST', headers: { Cookie: cookie, 'Content-Type': 'application/json', Host: '127.0.0.1', ...extra }, body: '{"mode":"home"}' });
  const r1 = await post({ Origin: 'https://evil.example', 'Sec-Fetch-Site': 'cross-site' }); ok(r1.status === 419, 'POST venu d\'un AUTRE site (Sec-Fetch-Site: cross-site) : refusé (' + r1.status + ')');
  const r2 = await post({ Origin: 'https://evil.example' }); ok(r2.status === 419, 'POST avec une origine étrangère : refusé (' + r2.status + ')');
  const r3 = await post({ 'Sec-Fetch-Site': 'same-site', Origin: 'https://autre.127.0.0.1' }); ok(r3.status === 419, 'POST d\'un sous-domaine voisin (same-site) : refusé (' + r3.status + ')');
  const r4 = await post({}); ok(r4.status === 419, 'POST sans jeton ni en-têtes de navigateur (script) : refusé (' + r4.status + ')');
  const r5 = await post({ 'X-CSRF-TOKEN': 'faux' }); ok(r5.status === 419, 'jeton CSRF faux : refusé (' + r5.status + ')');
  const r6 = await post({ 'X-XSRF-TOKEN': xsrf }); ok(r6.status !== 419, 'avec le bon jeton : accepté (' + r6.status + ')');
  // ===== cache des pages connectées =====
  const hdr = await raw('/', { headers: { Cookie: cookie, Host: '127.0.0.1' } }); ok(/no-store/.test(hdr.headers['cache-control'] || ''), 'pages connectées : Cache-Control ' + hdr.headers['cache-control']);
  const hdr2 = await raw('/evenements/liste', { headers: { Cookie: cookie, Host: '127.0.0.1', Accept: 'application/json' } }); ok(/no-store/.test(hdr2.headers['cache-control'] || ''), 'API connectée : Cache-Control ' + hdr2.headers['cache-control']);
  await browser.close(); console.log(failed ? `${failed} échec(s)` : 'Tout est vert'); process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
