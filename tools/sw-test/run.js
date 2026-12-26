// Essais du service worker (app/public/sw.js) dans un environnement simulé : node tools/sw-test/run.js
const fs = require('fs');
const vm = require('vm');
const path = require('path');
const src = fs.readFileSync(path.join(__dirname, '../../app/public/sw.js'), 'utf8');
let failed = 0;
const ok = (c, m) => { console.log((c ? 'OK   ' : 'ÉCHEC') + ' ' + m); if (!c) failed++; };

function env({ online = true } = {}) {
  const handlers = {};
  const log = { cachePut: [], cacheAdd: [], deleted: [], shown: [], opened: [], focused: [], navigated: [], fetched: [], subscribed: [], skip: 0, claim: 0 };
  const cache = { add: async (u) => { log.cacheAdd.push(u); }, put: async (...a) => { log.cachePut.push(a); }, addAll: async (u) => { log.cacheAdd.push(...u); } };
  const clientsList = [];
  const self = {
    location: { origin: 'https://nvr.example.org' },
    addEventListener: (t, f) => { handlers[t] = f; },
    skipWaiting: async () => { log.skip++; },
    clients: { claim: async () => { log.claim++; }, matchAll: async () => clientsList, openWindow: async (u) => { log.opened.push(u); } },
    registration: { showNotification: async (t, o) => { log.shown.push([t, o]); }, pushManager: { subscribe: async (o) => { log.subscribed.push(o); return { toJSON: () => ({ endpoint: 'https://fcm.googleapis.com/new', keys: { p256dh: 'p', auth: 'a' } }) }; } } },
  };
  const ctx = {
    self, URL, Response: class { static error() { return { error: true }; } }, Uint8Array, btoa: (s) => Buffer.from(s, 'binary').toString('base64'), atob: (s) => Buffer.from(s, 'base64').toString('binary'), Number, JSON, String, Promise,
    caches: { open: async () => cache, keys: async () => ['nvr-sw-0', 'nvr-sw-1', 'autre'], delete: async (k) => { log.deleted.push(k); }, match: async (u) => (u === '/offline.html' ? { offline: true } : undefined) },
    fetch: async (r, o) => { log.fetched.push([typeof r === 'string' ? r : 'req', o]); if (!online && typeof r !== 'string') throw new Error('hors ligne'); return { net: true, json: async () => ({ key: 'AAAA' }) }; },
  };
  vm.createContext(ctx); vm.runInContext(src, ctx);
  const fire = async (type, ev) => { const waits = []; ev.waitUntil = (p) => waits.push(p); ev.respondWith = ev.respondWith || ((p) => waits.push(p)); handlers[type](ev); await Promise.all(waits); return waits; };
  return { handlers, log, fire, self, clientsList };
}

(async () => {
  // installation / activation
  let e = env();
  await e.fire('install', {});
  ok(JSON.stringify(e.log.cacheAdd) === '["/offline.html"]' && e.log.skip === 1, 'installation : seule la page hors ligne est mise en cache');
  await e.fire('activate', {});
  ok(e.log.deleted.join() === 'nvr-sw-0,autre' && e.log.claim === 1, 'activation : anciens caches supprimés, contrôle des pages repris');

  // jamais de cache de vidéo / image / API / page authentifiée
  const responded = [];
  for (const [mode, url] of [['cors', '/api/x'], ['no-cors', '/rec/seg/5'], ['same-origin', '/evenements/3/image'], ['cors', '/_s/ws?src=cam1_sub'], ['no-cors', '/icons/x.png'], ['cors', '/live/layouts']]) {
    let called = false; await e.handlers.fetch({ request: { mode, url, method: 'GET' }, respondWith: () => { called = true; } }); responded.push(called);
  }
  ok(responded.every((c) => c === false), 'requêtes non-navigation (vidéo, image, API, flux) : jamais interceptées');
  let res; await e.handlers.fetch({ request: { mode: 'navigate', url: '/evenements' }, respondWith: (p) => { res = p; } });
  ok((await res).net === true && e.log.cachePut.length === 0, 'navigation : réponse du réseau renvoyée telle quelle, rien n\'est mis en cache');
  e = env({ online: false });
  await e.handlers.fetch({ request: { mode: 'navigate', url: '/evenements' }, respondWith: (p) => { res = p; } });
  ok((await res).offline === true && e.log.cachePut.length === 0, 'navigation hors ligne : page générique « hors ligne » (sans donnée)');

  // push
  e = env();
  await e.fire('push', { data: { json: () => ({ title: 'Portail', body: 'Personne détectée · 15:42', tag: 'cam-1', url: '/lecture?camera=1&t=2026-12-26T14:42:05Z', ts: 1798300000, renotify: true, image: 'https://nvr.example.org/notif/image/5?signature=abc' }) } });
  let [title, o] = e.log.shown[0];
  ok(title === 'Portail' && o.body === 'Personne détectée · 15:42' && o.tag === 'cam-1' && o.data.url === '/lecture?camera=1&t=2026-12-26T14:42:05Z' && o.renotify === true && o.timestamp === 1798300000000 && o.image.startsWith('https://nvr.example.org/notif/image/5'), 'push : notification complète (titre, texte, étiquette, lien, image du même site)');
  ok(o.icon === '/icons/icon-192.png' && o.badge === '/icons/badge-96.png', 'push : icône et pastille de l\'application');
  e = env();
  await e.fire('push', { data: { json: () => ({ title: 'X'.repeat(300) + '\u0000', body: 'a\u0007b'.repeat(200), url: 'https://evil.example.com/phishing', image: 'https://evil.example.com/track.png', tag: 't'.repeat(200) }) } });
  [title, o] = e.log.shown[0];
  ok(title.length === 80 && o.body.length === 240 && !/[\u0000-\u001f]/.test(title + o.body) && o.tag.length === 64, 'push : textes bornés, caractères de contrôle retirés');
  ok(o.data.url === '/' && o.image === undefined, 'push : lien vers un autre site → « / » ; image d\'un autre site ignorée (pas de suivi)');
  e = env();
  await e.fire('push', { data: { json: () => { throw new Error('json invalide'); } } });
  ok(e.log.shown.length === 1 && e.log.shown[0][0] === 'NVR', 'push illisible : une notification générique reste affichée (exigence iOS)');
  e = env(); await e.fire('push', {});
  ok(e.log.shown.length === 1, 'push sans données : notification générique');

  // clic
  const click = async (url, clients) => { const x = env(); x.clientsList.push(...clients); let closed = false; await x.fire('notificationclick', { notification: { close: () => { closed = true; }, data: { url } } }); return { x, closed }; };
  let r = await click('/lecture?camera=2&t=2026-12-26T10:00:00Z', []);
  ok(r.closed && r.x.log.opened[0] === '/lecture?camera=2&t=2026-12-26T10:00:00Z', 'clic : aucune fenêtre ouverte → ouvre la relecture à l\'instant de l\'événement');
  const win = { url: 'https://nvr.example.org/', focus: async function () { r2.focused = true; }, navigate: async function (u) { r2.nav = u; } }; const r2 = {};
  r = await click('/lecture?camera=1&t=2026-12-26T10:00:00Z', [win]);
  ok(r2.focused && r2.nav === '/lecture?camera=1&t=2026-12-26T10:00:00Z' && r.x.log.opened.length === 0, 'clic : fenêtre déjà ouverte → mise au premier plan et ouverte sur l\'événement');
  r = await click('https://evil.example.com/x', []);
  ok(r.x.log.opened[0] === '/', 'clic : lien vers un autre site refusé');

  // renouvellement d'abonnement
  e = env();
  const old = { endpoint: 'https://fcm.googleapis.com/old', options: { applicationServerKey: new Uint8Array([4, 1, 2, 3]).buffer }, getKey: () => new Uint8Array([9, 9, 9, 9]).buffer };
  await e.fire('pushsubscriptionchange', { oldSubscription: old });
  const call = e.log.fetched.find((f) => f[0] === '/push/renouveler'); const body = JSON.parse(call[1].body);
  ok(e.log.subscribed.length === 1 && e.log.subscribed[0].userVisibleOnly === true && Buffer.from(e.log.subscribed[0].applicationServerKey).toString('hex') === '04010203', 're-abonnement avec la même clé serveur (VAPID)');
  ok(call[1].method === 'POST' && call[1].credentials === 'omit' && body.old_endpoint === old.endpoint && body.old_auth === 'CQkJCQ' && body.subscription.endpoint === 'https://fcm.googleapis.com/new', 'renouvellement envoyé au serveur : ancienne adresse + secret, nouvel abonnement, sans cookie');
  e = env();
  await e.fire('pushsubscriptionchange', { oldSubscription: { endpoint: 'https://fcm.googleapis.com/old', options: {}, getKey: () => null } });
  ok(e.log.fetched.some((f) => f[0] === '/push/cle') && e.log.subscribed.length === 1, 'clé serveur absente : relue sur /push/cle');

  ok(!/cache\.put|caches\.open\([^)]*\)\.then\([^)]*put/.test(src) && !/\.addAll\(/.test(src), 'code : aucun appel à cache.put / addAll (contrôle statique)');
  console.log(failed ? `${failed} échec(s)` : 'Tout est vert');
  process.exit(failed ? 1 : 0);
})().catch((x) => { console.error(x); process.exit(2); });
