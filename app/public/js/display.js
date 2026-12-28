'use strict';
/* Écran d'affichage (tablette / télévision), sans compte. Deux états :
   1. non appairé : demande un code au serveur, l'affiche en grand, attend que l'administrateur le saisisse ;
   2. appairé (cookie d'écran) : grille de flux en direct (secondaire ; principal si 1 case et autorisé), rotation, horloge, mise en évidence des événements.
   Le serveur a le dernier mot : si l'écran est révoqué, la configuration répond 401 et l'écran revient à l'appairage. Aucun texte du serveur n'est inséré en HTML. */
(function () {
  const $ = (id) => document.getElementById(id);
  const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
  const tz = document.body.dataset.tz || 'Europe/Paris';
  let secret = null, state = { cams: [], cfg: {}, sig: '' }, players = [], cells = new Map(), page = 0, rotTimer = null, holdUntil = 0, lastEvent = -1, tick = 0;

  // ---------------------------------------------------------------- appairage ----------------------------------------------------------------
  async function pairing() {
    $('wall').hidden = true; $('pair').hidden = false; stopAll();
    for (;;) {
      let r;
      try { r = await fetch('/ecran/code', { method: 'POST', headers: { Accept: 'application/json' }, credentials: 'same-origin' }); } catch (e) { $('pair_state').textContent = 'Serveur injoignable… nouvelle tentative.'; await sleep(5000); continue; }
      if (r.status === 429) { $('pair_state').textContent = 'Trop de demandes : patientez quelques minutes.'; await sleep(30000); continue; }
      if (!r.ok) { await sleep(10000); continue; }
      const j = await r.json(); secret = j.secret; $('pair_code').textContent = j.code; $('pair_state').textContent = 'En attente de l\'association… (le code est valable ' + Math.round(j.expires_in / 60) + ' minutes)';
      const until = Date.now() + j.expires_in * 1000;
      while (Date.now() < until) {
        await sleep(3000);
        try {
          const s = await fetch('/ecran/etat', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ secret }), credentials: 'same-origin' });
          if (s.status === 410) break;
          if (s.ok && (await s.json()).state === 'paired') { location.reload(); return; }
        } catch (e) { /* réseau coupé : on réessaie */ }
      }
    }
  }

  // ---------------------------------------------------------------- affichage ----------------------------------------------------------------
  const sizeFor = (cfg, n) => (cfg.size === 'auto' || !cfg.size ? (n <= 1 ? 1 : n <= 4 ? 4 : n <= 6 ? 6 : n <= 9 ? 9 : 16) : Number(cfg.size));

  function stopAll() { clearTimeout(rotTimer); players.forEach((p) => { try { p.stop(); } catch (e) { /* déjà arrêté */ } }); players = []; cells = new Map(); }

  function build() {
    stopAll();
    const grid = $('grid'); grid.replaceChildren();
    const { cams, cfg } = state;
    if (!cams.length) { showMsg('Aucune caméra à afficher sur cet écran.'); return; }
    hideMsg();
    const size = sizeFor(cfg, cams.length), pages = Math.ceil(cams.length / size);
    page = pages > 0 ? page % pages : 0;
    const shown = cams.slice(page * size, page * size + size);
    const base = { 1: 1, 4: 2, 6: 3, 9: 3, 16: 4 }[size] || 2, useCols = Math.max(1, Math.min(base, shown.length)), useRows = Math.max(1, Math.ceil(shown.length / useCols));
    grid.style.gridTemplateColumns = 'repeat(' + useCols + ', minmax(0, 1fr))'; grid.style.gridTemplateRows = 'repeat(' + useRows + ', minmax(0, 1fr))';
    const kind = size === 1 && cfg.allow_main ? 'main' : 'sub';
    shown.forEach((c) => {
      const cell = document.createElement('div'); cell.className = 'cell';
      const v = document.createElement('video'); v.muted = true; v.autoplay = true; v.playsInline = true; v.setAttribute('playsinline', ''); v.disablePictureInPicture = true; v.controls = false;
      const st = document.createElement('div'); st.className = 'state'; st.textContent = 'Connexion…';
      cell.append(v, st);
      if (cfg.names) { const n = document.createElement('div'); n.className = 'name'; n.textContent = c.name; cell.append(n); }
      grid.append(cell); cells.set(c.id, cell);
      const p = new window.NvrPlayer.LivePlayer(v, c.id, kind, (s) => { st.hidden = s === 'webrtc' || s === 'mse'; st.textContent = s === 'offline' ? 'Caméra hors ligne' : 'Connexion…'; });
      players.push(p); p.start();
    });
    if (pages > 1 && cfg.rotate_s > 0) rotTimer = setTimeout(rotate, cfg.rotate_s * 1000);
  }

  function rotate() { if (Date.now() < holdUntil) { rotTimer = setTimeout(rotate, 2000); return; } page++; build(); }

  function showMsg(t) { const m = $('msg'); m.textContent = t; m.hidden = false; }
  function hideMsg() { $('msg').hidden = true; }

  function clock() {
    const c = $('clock'); c.hidden = !state.cfg.clock; if (c.hidden) return;
    c.textContent = new Date().toLocaleTimeString('fr-FR', { timeZone: tz, hour: '2-digit', minute: '2-digit' });
  }

  async function loadConfig() {
    let r;
    try { r = await fetch('/ecran/config', { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' }); } catch (e) { return 'offline'; }
    if (r.status === 401) return 'revoked';
    if (!r.ok) return 'offline';
    const j = await r.json(); const sig = JSON.stringify([j.cameras, j.config]);
    if (sig !== state.sig) { state = { cams: j.cameras, cfg: j.config, sig }; page = 0; build(); }
    return 'ok';
  }

  async function alerts() {
    try {
      const r = await fetch('/ecran/alertes' + (lastEvent >= 0 ? '?since_id=' + lastEvent : ''), { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
      if (!r.ok) return;
      const j = await r.json(); const first = lastEvent < 0; lastEvent = j.last_id;
      if (first) return;                                              // au démarrage : pas de rappel des événements passés
      j.events.forEach((e) => {
        const cell = cells.get(e.camera_id);
        if (cell) { cell.classList.add('hot'); setTimeout(() => cell.classList.remove('hot'), 8000); return; }
        // Caméra d'une autre page de la rotation : on y va et on y reste un moment.
        const size = sizeFor(state.cfg, state.cams.length), idx = state.cams.findIndex((c) => c.id === e.camera_id);
        if (idx >= 0) { page = Math.floor(idx / size); holdUntil = Date.now() + 20000; build(); const c2 = cells.get(e.camera_id); if (c2) { c2.classList.add('hot'); setTimeout(() => c2.classList.remove('hot'), 8000); } }
      });
    } catch (e) { /* réseau */ }
  }

  async function keepAwake() { try { if ('wakeLock' in navigator) { const l = await navigator.wakeLock.request('screen'); l.addEventListener('release', () => { if (!document.hidden) keepAwake(); }); } } catch (e) { /* non pris en charge ou refusé */ } }

  async function wall() {
    $('pair').hidden = true; $('wall').hidden = false; keepAwake();
    document.addEventListener('visibilitychange', () => { if (!document.hidden) keepAwake(); });
    const st = await loadConfig();
    if (st === 'revoked') { await pairing(); return; }
    clock(); alerts();
    setInterval(clock, 10000);
    setInterval(alerts, 5000);
    setInterval(async () => {
      tick++;
      const s = await loadConfig();
      if (s === 'revoked') { location.reload(); return; }
      // Remise à neuf quotidienne (fuites mémoire des navigateurs de télévision) : entre 4 h et 5 h, une seule fois.
      const h = Number(new Date().toLocaleString('en-GB', { timeZone: tz, hour: '2-digit', hour12: false }));
      if (h === 4 && tick > 120) location.reload();
    }, 30000);
  }

  if (document.body.dataset.paired === '1') wall(); else pairing();
})();
