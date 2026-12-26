'use strict';
/* PWA : enregistrement du service worker, invite d'installation (Android / Chrome), état des notifications. iOS : le push n'existe que pour l'application AJOUTÉE à l'écran d'accueil. */
(function () {
  const csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content;
  const standalone = () => window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
  const ua = navigator.userAgent || '';
  const ios = /iPhone|iPad|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  const swOk = 'serviceWorker' in navigator;
  let deferred = null;
  const unb64 = (s) => { const p = '='.repeat((4 - (s.length % 4)) % 4); const r = atob((s + p).replace(/-/g, '+').replace(/_/g, '/')); return Uint8Array.from(r, (c) => c.charCodeAt(0)); };
  const post = (url, body) => fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify(body || {}), credentials: 'same-origin' });

  window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); deferred = e; document.dispatchEvent(new CustomEvent('nvr:installable')); });
  window.addEventListener('appinstalled', () => { deferred = null; document.dispatchEvent(new CustomEvent('nvr:installed')); });

  const reg = swOk ? navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => null) : Promise.resolve(null);

  async function subscription() {
    const r = await reg; return r && r.pushManager ? r.pushManager.getSubscription() : null;
  }
  /** Abonne cet appareil (à appeler depuis un geste de l'utilisateur) puis l'enregistre sur le serveur. */
  async function subscribe() {
    if (!(await pushSupported())) throw new Error('unsupported');
    const perm = Notification.permission === 'granted' ? 'granted' : await Notification.requestPermission();
    if (perm !== 'granted') throw new Error('denied');
    const r = await reg; let sub = await r.pushManager.getSubscription();
    if (!sub) { const key = (await (await fetch('/push/cle', { credentials: 'same-origin' })).json()).key; sub = await r.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: unb64(key) }); }
    const res = await post('/push/abonnement', sub.toJSON());
    if (!res.ok) throw new Error('server');
    return sub;
  }
  async function unsubscribe() {
    const sub = await subscription(); if (!sub) return;
    await post('/push/desabonnement', { endpoint: sub.endpoint }); await sub.unsubscribe();
  }
  async function pushSupported() { const r = await reg; return !!(r && 'PushManager' in window && 'Notification' in window); }
  async function install() { if (!deferred) return false; deferred.prompt(); const c = await deferred.userChoice; deferred = null; return c.outcome === 'accepted'; }

  // À chaque ouverture : si l'appareil est déjà abonné, on rafraîchit son enregistrement côté serveur (renouvellement manqué, autre compte, etc.).
  reg.then(async () => {
    if (!document.querySelector('meta[name="csrf-token"]') || !('Notification' in window) || Notification.permission !== 'granted') return;
    const sub = await subscription(); if (sub && document.body.dataset.auth === '1') post('/push/abonnement', sub.toJSON()).catch(() => {});
  });

  window.NvrPwa = { get standalone() { return standalone(); }, ios, swOk, get canInstall() { return !!deferred; }, install, subscribe, unsubscribe, subscription, pushSupported };
})();
