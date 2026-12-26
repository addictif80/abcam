'use strict';
/* Service worker : NOTIFICATIONS PUSH, rien d'autre.
 * Il ne met JAMAIS en cache une vidéo, une image, une réponse d'API ni une page authentifiée : la seule entrée du cache est la page générique « hors ligne »
 * (aucune donnée). Les requêtes qui ne sont pas des navigations ne sont pas interceptées. */
const CACHE = 'nvr-sw-1';
const OFFLINE = '/offline.html';
const ORIGIN = self.location.origin;

self.addEventListener('install', (e) => {
  e.waitUntil(caches.open(CACHE).then((c) => c.add(OFFLINE)).then(() => self.skipWaiting()));
});
self.addEventListener('activate', (e) => {
  e.waitUntil((async () => {
    for (const k of await caches.keys()) if (k !== CACHE) await caches.delete(k);
    await self.clients.claim();
  })());
});
self.addEventListener('fetch', (e) => {
  const r = e.request;
  if (r.mode !== 'navigate') return;                                   // vidéo, images, API : jamais interceptés
  e.respondWith(fetch(r).catch(async () => (await caches.match(OFFLINE)) || Response.error()));
});

/** Adresse relative au site, ou « / » : une notification ne peut jamais ouvrir un autre site. */
function safeUrl(u) {
  try { const x = new URL(String(u || '/'), ORIGIN); return x.origin === ORIGIN ? x.pathname + x.search + x.hash : '/'; } catch (_) { return '/'; }
}
const text = (v, max) => (typeof v === 'string' ? v.replace(/[\u0000-\u001f]/g, ' ').slice(0, max) : '');

self.addEventListener('push', (e) => {
  e.waitUntil((async () => {
    let d = {};
    try { d = e.data ? e.data.json() : {}; } catch (_) { d = {}; }
    const o = {
      body: text(d.body, 240), tag: text(d.tag, 64) || 'nvr', icon: '/icons/icon-192.png', badge: '/icons/badge-96.png',
      data: { url: safeUrl(d.url) }, timestamp: Number.isFinite(d.ts) ? d.ts * 1000 : Date.now(),
    };
    if (d.renotify === true) o.renotify = true;
    if (typeof d.image === 'string') { try { const i = new URL(d.image, ORIGIN); if (i.origin === ORIGIN) o.image = i.href; } catch (_) { /* image ignorée */ } }
    await self.registration.showNotification(text(d.title, 80) || 'NVR', o);              // iOS exige qu'un push montre toujours une notification
  })());
});

self.addEventListener('notificationclick', (e) => {
  e.notification.close();
  const url = safeUrl(e.notification.data && e.notification.data.url);
  e.waitUntil((async () => {
    const all = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const c of all) {
      if (c.url.startsWith(ORIGIN) && 'focus' in c) { await c.focus(); if ('navigate' in c) await c.navigate(url); return; }
    }
    await self.clients.openWindow(url);
  })());
});

const b64 = (buf) => { if (!buf) return ''; let s = ''; new Uint8Array(buf).forEach((b) => { s += String.fromCharCode(b); }); return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, ''); };
const unb64 = (s) => { const p = '='.repeat((4 - (s.length % 4)) % 4); const r = atob((s + p).replace(/-/g, '+').replace(/_/g, '/')); return Uint8Array.from(r, (c) => c.charCodeAt(0)); };

/** Le navigateur a renouvelé (ou perdu) l'abonnement : on s'abonne de nouveau et on prévient le serveur, qui reconnaît l'ancien par son adresse ET son secret. */
self.addEventListener('pushsubscriptionchange', (e) => {
  e.waitUntil((async () => {
    const old = e.oldSubscription || null;
    let sub = e.newSubscription || null;
    if (!sub) {
      let key = old && old.options && old.options.applicationServerKey ? new Uint8Array(old.options.applicationServerKey) : null;
      if (!key) { const r = await fetch('/push/cle', { credentials: 'omit' }); key = unb64((await r.json()).key); }
      sub = await self.registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key });
    }
    await fetch('/push/renouveler', {
      method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, credentials: 'omit',
      body: JSON.stringify({ old_endpoint: old ? old.endpoint : null, old_auth: old ? b64(old.getKey('auth')) : null, subscription: sub.toJSON() }),
    });
  })());
});
