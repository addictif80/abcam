'use strict';
/* Relecture : jusqu'à 4 caméras lues en même temps sur UNE horloge commune, chronologie zoomable (1 min → jour), marqueurs d'événements,
   aperçus au survol, saut d'événement en événement, mode « événements seulement », signets, instantané, export, conservation.
   Heures UTC en base et dans l'API, affichage en heure locale (fuseau du serveur). Chaque voie enchaîne les segments sur deux <video> (le suivant est préchargé). */
(function () {
  const root = document.getElementById('pb');
  if (!root || !document.getElementById('tl')) return;
  const $ = (id) => document.getElementById(id);
  const TZ = root.dataset.tz;
  const CAMS = JSON.parse(root.dataset.cameras);
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const MIN = 60000, HOUR = 3600000, DAY = 86400000;
  const TYPES = { motion: ['〰', 'Mouvement', '#e0a030'], person: ['🧍', 'Personne', '#e5484d'], vehicle: ['🚗', 'Véhicule', '#3b82f6'], animal: ['🐾', 'Animal', '#34a853'], package: ['📦', 'Colis', '#a855f7'] };
  const typeOf = (t) => TYPES[t] || TYPES.motion;
  const LEVELS = [[MIN, '1 min'], [5 * MIN, '5 min'], [15 * MIN, '15 min'], [HOUR, '1 h'], [6 * HOUR, '6 h'], [DAY, 'Jour']];
  const PRE = 3000, POST = 6000, MAX_LANES = 4;
  const tfmt = new Intl.DateTimeFormat('fr-FR', { timeZone: TZ, hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23' });
  const hmfmt = new Intl.DateTimeFormat('fr-FR', { timeZone: TZ, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
  const dtfmt = new Intl.DateTimeFormat('fr-FR', { timeZone: TZ, day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23' });
  const parts = (ms) => Object.fromEntries(new Intl.DateTimeFormat('en-CA', { timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23' }).formatToParts(new Date(ms)).map((p) => [p.type, p.value]));
  const dayStr = (ms) => { const p = parts(ms); return p.year + '-' + p.month + '-' + p.day; };
  const offsetAt = (ms) => { const p = parts(ms); return Date.UTC(+p.year, +p.month - 1, +p.day, +p.hour, +p.minute, +p.second) - Math.floor(ms / 1000) * 1000; };
  /** Minuit LOCAL d'un jour « AAAA-MM-JJ » en ms UTC (gère les journées de 23 h et 25 h). */
  function localMidnight(str) {
    const [y, m, d] = str.split('-').map(Number); const guess = Date.UTC(y, m - 1, d);
    let t = guess - offsetAt(guess); t = guess - offsetAt(t); return t;
  }
  const addDays = (str, n) => { const [y, m, d] = str.split('-').map(Number); return dayStr(Date.UTC(y, m - 1, d + n, 12)); };

  let lanes = [], cur = Date.now(), level = 5, playing = false, speed = 1, frameDt = 1 / 15;
  let scrubbing = false, sel = null, markIn = null, markOut = null, eventsOnly = false, canExport = false;
  let fetchCenter = 0, fetchSeq = 0, lastTick = performance.now();
  const filters = new Set(Object.keys(TYPES));

  async function getJson(url) { const r = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' }); return r.ok ? r.json() : null; }
  async function post(url, body) {
    const r = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify(body || {}), credentials: 'same-origin' });
    let j = null; try { j = await r.json(); } catch (e) { /* corps vide */ }
    return { status: r.status, data: j || {} };
  }
  const rate = () => Math.max(0.0625, Math.abs(speed));                                                 // `speed` < 0 : lecture arrière, faite par déplacements successifs (le lecteur HTML ne sait pas reculer)
  const msg = (t) => { $('pbmsg').textContent = t || ''; };
  const actmsg = (t) => { $('actmsg').textContent = t || ''; };
  const iso = (ms) => new Date(ms).toISOString();

  // ---- voies (une par caméra) -----------------------------------------------------------------------------------------------
  function makeLane(c) {
    const el = document.createElement('div'); el.className = 'lane pbwrap';
    const mk = () => { const v = document.createElement('video'); v.className = 'pbvideo'; v.playsInline = true; v.muted = true; v.setAttribute('playsinline', ''); return v; };
    const a = mk(), b = mk(); b.hidden = true;
    const label = document.createElement('span'); label.className = 'lanelabel'; label.textContent = c.name;
    const m = document.createElement('div'); m.className = 'lanemsg';
    const snd = document.createElement('button'); snd.type = 'button'; snd.className = 'snd'; snd.hidden = true; snd.dataset.sound = c.id;
    el.append(a, b, label, m, snd);
    const l = { id: c.id, name: c.name, el, active: a, idle: b, msgEl: m, snd, segs: [], events: [], marks: [], activeSeg: null, preloaded: null, seq: 0, loading: false };
    snd.addEventListener('click', () => { soundLane = soundLane === c.id ? null : c.id; applySound(); });
    if ('requestVideoFrameCallback' in HTMLVideoElement.prototype) {      // durée réelle d'une image (avance image par image)
      [a, b].forEach((v) => { let last = null; const cb = (now, meta) => { if (last !== null && meta.mediaTime > last && meta.mediaTime - last < 0.5) frameDt = meta.mediaTime - last; last = meta.mediaTime; v.requestVideoFrameCallback(cb); }; v.requestVideoFrameCallback(cb); });
    }
    return l;
  }
  // ---- son : coupé par défaut ; une seule voie à la fois ; le bouton n'apparaît que si le segment affiché a été enregistré avec du son ----------------------------------
  let soundLane = null;
  const svgIcon = (name) => { const s = document.createElementNS('http://www.w3.org/2000/svg', 'svg'); s.setAttribute('class', 'ic'); const u = document.createElementNS('http://www.w3.org/2000/svg', 'use'); u.setAttribute('href', '#i-' + name); s.append(u); return s; };
  function applySound() {
    lanes.forEach((l) => {
      const has = !!(l.activeSeg && l.activeSeg.audio), on = soundLane === l.id && has, audible = speed > 0 && speed <= 2;      // pas de son en lecture arrière ni au-delà de ×2
      l.active.muted = !(on && audible); l.idle.muted = !(soundLane === l.id && audible);                                    // la voie qui a le son garde le son d'un segment à l'autre
      l.snd.hidden = !has && soundLane !== l.id;
      if (l.snd.dataset.on !== String(on)) { l.snd.dataset.on = String(on); l.snd.setAttribute('aria-pressed', on ? 'true' : 'false'); l.snd.setAttribute('aria-label', (on ? 'Couper le son de ' : 'Activer le son de ') + l.name); l.snd.replaceChildren(svgIcon(on ? 'sound' : 'mute')); }
    });
  }
  setInterval(applySound, 400);

  function setLanes(ids) {
    const old = new Map(lanes.map((l) => [l.id, l]));
    lanes = ids.map((id) => old.get(id) || makeLane(CAMS.find((c) => c.id === id)));
    if (soundLane !== null && !ids.includes(soundLane)) soundLane = null;
    old.forEach((l, id) => { if (!ids.includes(id)) { l.active.pause(); l.idle.pause(); l.active.removeAttribute('src'); l.idle.removeAttribute('src'); l.el.remove(); } });
    $('pbgrid').replaceChildren(...lanes.map((l) => l.el));
    renderChips(); draw();
  }
  function renderChips() {
    const box = $('camchips'); box.replaceChildren();
    CAMS.forEach((c) => {
      const b = document.createElement('button'); b.type = 'button'; b.className = 'chip'; b.dataset.cam = c.id;
      const idx = lanes.findIndex((l) => l.id === c.id);
      b.setAttribute('aria-pressed', idx >= 0 ? 'true' : 'false'); b.textContent = c.name + (idx === 0 && lanes.length > 1 ? ' ★' : '');
      b.addEventListener('click', () => toggleCam(c.id)); box.appendChild(b);
    });
  }
  async function toggleCam(id) {
    const ids = lanes.map((l) => l.id);
    if (ids.includes(id)) { if (ids.length === 1) return; ids.splice(ids.indexOf(id), 1); }
    else if (ids.length >= MAX_LANES) { msg('Quatre caméras au plus en même temps.'); return; }
    else ids.push(id);
    setLanes(ids); await loadData(); if (lanes.some((l) => l.segs.length)) seek(cur, playing);
  }

  // ---- données (±23 h autour de l'instant courant, rechargées quand on s'en éloigne) ---------------------------------------
  async function loadData() {
    const seq = ++fetchSeq, center = cur, f = center - 23 * HOUR, t = center + 23 * HOUR;
    await Promise.all(lanes.map(async (l) => {
      const r = await getJson('/rec/' + l.id + '/range?from=' + encodeURIComponent(iso(f)) + '&to=' + encodeURIComponent(iso(t)));
      if (seq !== fetchSeq || !r) return;
      l.segs = r.segments.map((s) => ({ id: s.id, start: Date.parse(s.start), end: Date.parse(s.end), locked: s.locked, audio: !!s.audio }));
      l.events = r.events.map((e) => ({ id: e.id, cam: l.id, start: Date.parse(e.start), end: Date.parse(e.end), type: e.type, confidence: e.confidence, locked: e.locked, thumb: e.has_thumb, bbox: e.bbox }));
      l.marks = r.bookmarks.map((m) => ({ id: m.id, at: Date.parse(m.at), label: m.label, mine: m.mine }));
      if (l === lanes[0]) { canExport = r.can_export; $('actions').hidden = !canExport; }
    }));
    if (seq !== fetchSeq) return;
    fetchCenter = center; updateCover(); renderBookmarks(); draw();
  }
  function renderBookmarks() {
    const box = $('bmlist'), l = lanes[0]; box.replaceChildren(); if (!l) return;
    l.marks.slice(-12).forEach((m) => {
      const row = document.createElement('div'); row.className = 'row'; row.style.cssText = 'align-items:center;gap:.3rem;margin:.15rem 0';
      const go = document.createElement('button'); go.type = 'button'; go.className = 'sec sm'; go.dataset.bm = m.id; go.textContent = '⚑ ' + dtfmt.format(new Date(m.at)) + ' · ' + m.label; go.addEventListener('click', () => seek(m.at - PRE, true)); row.appendChild(go);
      if (m.mine) {
        const del = document.createElement('button'); del.type = 'button'; del.className = 'sec sm'; del.dataset.del = m.id; del.textContent = '✕'; del.setAttribute('aria-label', 'Supprimer ce signet');
        del.addEventListener('click', async () => { const r = await post('/rec/signets/' + m.id + '/supprimer'); actmsg(r.status === 200 ? 'Signet supprimé.' : 'Suppression refusée.'); await loadData(); }); row.appendChild(del);
      }
      box.appendChild(row);
    });
  }
  function updateCover() {
    const l = lanes[0]; if (!l) return;
    const d = dayStr(cur), t0 = localMidnight(d), t1 = localMidnight(addDays(d, 1));
    const total = l.segs.reduce((a, s) => a + Math.max(0, Math.min(s.end, t1) - Math.max(s.start, t0)), 0);
    $('cover').textContent = l.segs.length && total > 0 ? Math.round(total / MIN) + ' min enregistrées' : 'Aucun enregistrement ce jour';
  }
  const segAt = (l, t) => l.segs.find((s) => s.start <= t && t < s.end);
  const segAfter = (l, t) => l.segs.find((s) => s.start > t);
  const nextStart = (t) => { const c = lanes.map((l) => segAfter(l, t)).filter(Boolean).map((s) => s.start); return c.length ? Math.min(...c) : null; };
  const visibleEvents = () => lanes.flatMap((l) => l.events).filter((e) => filters.has(e.type in TYPES ? e.type : 'motion')).sort((a, b) => a.start - b.start);

  // ---- chronologie -------------------------------------------------------------------------------------------------------------
  const cv = $('tl'), ctx = cv.getContext('2d');
  const AXIS = 22, ROW = 22;
  function win() {
    if (LEVELS[level][0] >= DAY) { const d = dayStr(cur); return [localMidnight(d), localMidnight(addDays(d, 1))]; }
    const s = LEVELS[level][0]; return [cur - s / 2, cur + s / 2];
  }
  function tickStep(span) { return span <= 90e3 ? 10e3 : span <= 6 * MIN ? MIN : span <= 20 * MIN ? 5 * MIN : span <= 80 * MIN ? 10 * MIN : span <= 8 * HOUR ? HOUR : 2 * HOUR; }
  function draw() {
    const need = AXIS + lanes.length * ROW + 6;
    if (cv.style.height !== need + 'px') cv.style.height = need + 'px';
    const dpr = window.devicePixelRatio || 1, w = cv.clientWidth, h = need;
    if (cv.width !== Math.round(w * dpr) || cv.height !== Math.round(h * dpr)) { cv.width = Math.round(w * dpr); cv.height = Math.round(h * dpr); }
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0); ctx.clearRect(0, 0, w, h);
    const [w0, w1] = win(), span = w1 - w0, x = (t) => ((t - w0) / span) * w;
    // enregistrements (orange = conservés)
    lanes.forEach((l, i) => {
      const y = AXIS + i * ROW;
      ctx.fillStyle = '#ffffff10'; ctx.fillRect(0, y + 2, w, ROW - 4);
      l.segs.forEach((s) => { if (s.end < w0 || s.start > w1) return; const a = x(Math.max(s.start, w0)), b = x(Math.min(s.end, w1)); ctx.fillStyle = s.locked ? '#d9a21b' : '#2f7dd1'; ctx.fillRect(a, y + 4, Math.max(1, b - a), ROW - 8); });
    });
    // plage choisie (début / fin)
    if (markIn !== null || markOut !== null) {
      const a = x(markIn !== null ? markIn : markOut), b = x(markOut !== null ? markOut : markIn);
      ctx.fillStyle = '#ffffff30'; ctx.fillRect(Math.min(a, b), AXIS - 2, Math.max(2, Math.abs(b - a)), h - AXIS + 2);
      ctx.fillStyle = '#fff'; if (markIn !== null) ctx.fillRect(x(markIn) - 1, AXIS - 2, 2, h); if (markOut !== null) ctx.fillRect(x(markOut) - 1, AXIS - 2, 2, h);
    }
    // événements : couleur par type, largeur minimale pour rester lisibles une fois dézoomé
    lanes.forEach((l, i) => {
      const y = AXIS + i * ROW;
      l.events.forEach((e) => {
        const t = e.type in TYPES ? e.type : 'motion'; if (!filters.has(t) || e.end < w0 || e.start > w1) return;
        const a = x(e.start), b = Math.max(a + 6, x(e.end)); ctx.fillStyle = typeOf(t)[2]; ctx.fillRect(a, y + 1, b - a, ROW - 2);
        if (sel && sel.id === e.id) { ctx.strokeStyle = '#fff'; ctx.lineWidth = 2; ctx.strokeRect(a - 1, y, b - a + 2, ROW); }
        if (b - a >= 15 || span <= HOUR) { ctx.font = '12px system-ui'; ctx.fillStyle = '#000'; ctx.fillText(typeOf(t)[0], a + 1, y + ROW - 6); }
        if (e.locked) { ctx.font = '9px system-ui'; ctx.fillStyle = '#fff'; ctx.fillText('🔒', Math.max(a, b - 10), y + 9); }
      });
      l.marks.forEach((m) => { if (m.at < w0 || m.at > w1) return; const xx = x(m.at); ctx.fillStyle = '#ffd37a'; ctx.beginPath(); ctx.moveTo(xx - 5, y); ctx.lineTo(xx + 5, y); ctx.lineTo(xx, y + 8); ctx.fill(); });
    });
    // graduations
    ctx.fillStyle = '#9fb0c0'; ctx.font = '11px system-ui'; ctx.strokeStyle = '#ffffff22';
    const step = tickStep(span), minGap = 52;
    let every = 1; while ((step / span) * w * every < minGap) every++;
    for (let t = Math.ceil(w0 / step) * step, i = 0; t < w1; t += step, i++) {
      const xx = x(t); ctx.beginPath(); ctx.moveTo(xx, AXIS - 4); ctx.lineTo(xx, h); ctx.stroke();
      if (Math.round(t / step) % every === 0) ctx.fillText(step < MIN ? tfmt.format(new Date(t)) : hmfmt.format(new Date(t)), xx + 2, 11);
    }
    ctx.fillStyle = '#ff4d4d'; ctx.fillRect(x(cur) - 1, 0, 2, h);
    $('clock').textContent = dtfmt.format(new Date(cur));
    const d = dayStr(cur); if ($('day').value !== d) { $('day').value = d; updateCover(); }
    $('zlabel').textContent = LEVELS[level][1];
    $('zin').disabled = level === 0; $('zout').disabled = level === LEVELS.length - 1;
    $('marktxt').textContent = markIn === null && markOut === null ? 'Sans plage : 30 s avant et après le curseur'
      : (markIn !== null ? tfmt.format(new Date(markIn)) : '…') + ' → ' + (markOut !== null ? tfmt.format(new Date(markOut)) : '…');
  }
  const geom = () => { const r = cv.getBoundingClientRect(), [w0, w1] = win(); return { r, w0, w1, w: r.width }; };
  const timeAtX = (cx) => { const g = geom(); return g.w0 + Math.min(1, Math.max(0, (cx - g.r.left) / g.w)) * (g.w1 - g.w0); };
  const laneAtY = (cy) => { const i = Math.floor((cy - cv.getBoundingClientRect().top - AXIS) / ROW); return lanes[Math.min(lanes.length - 1, Math.max(0, i))]; };
  function hitEvent(cx, cy) {
    const g = geom(), l = laneAtY(cy), px = (t) => g.r.left + ((t - g.w0) / (g.w1 - g.w0)) * g.w; let best = null, bd = 1e9;
    l.events.forEach((e) => {
      if (!filters.has(e.type in TYPES ? e.type : 'motion')) return;
      const a = px(e.start), b = Math.max(a + 6, px(e.end)), d = cx < a ? a - cx : cx > b ? cx - b : 0;
      if (d <= 6 && d < bd) { best = e; bd = d; }
    });
    return best;
  }
  function zoom(dir) { level = Math.min(LEVELS.length - 1, Math.max(0, level + dir)); draw(); }
  $('zin').addEventListener('click', () => zoom(-1)); $('zout').addEventListener('click', () => zoom(1));
  cv.addEventListener('wheel', (e) => { e.preventDefault(); zoom(e.deltaY < 0 ? -1 : 1); }, { passive: false });

  const ptrs = new Map(); let drag = null, pinch = null, wasPlaying = false;
  const dist = () => { const p = [...ptrs.values()]; return Math.hypot(p[0].x - p[1].x, p[0].y - p[1].y); };
  cv.addEventListener('pointerdown', (e) => {
    hidePop(); cv.setPointerCapture(e.pointerId); ptrs.set(e.pointerId, { x: e.clientX, y: e.clientY });
    if (ptrs.size === 2) { pinch = dist(); drag = null; return; }
    drag = { x0: e.clientX, y0: e.clientY, cur0: cur, moved: false, zoomed: level < LEVELS.length - 1 };
    wasPlaying = playing; scrubbing = true;
  });
  cv.addEventListener('pointermove', (e) => {
    if (ptrs.has(e.pointerId)) ptrs.set(e.pointerId, { x: e.clientX, y: e.clientY });
    if (pinch !== null && ptrs.size === 2) { const r = dist() / pinch; if (r > 1.5) { zoom(-1); pinch = dist(); } else if (r < 0.66) { zoom(1); pinch = dist(); } return; }
    if (drag) {
      const dx = e.clientX - drag.x0; if (Math.abs(dx) > 5) drag.moved = true;
      if (drag.moved) {
        const g = geom();
        cur = Math.min(Date.now(), drag.zoomed ? drag.cur0 - (dx / g.w) * (g.w1 - g.w0) : timeAtX(e.clientX));   // zoomé : on fait glisser le temps sous le doigt
        draw();
      }
    } else if (e.pointerType === 'mouse' && e.buttons === 0) hover(e);
  });
  const endPtr = (e) => {
    ptrs.delete(e.pointerId);
    if (pinch !== null) { if (ptrs.size < 2) pinch = null; if (ptrs.size === 0) scrubbing = false; drag = null; return; }
    if (!drag) return;
    const d = drag; drag = null; scrubbing = false;
    if (e.type === 'pointercancel') { cur = d.cur0; draw(); return; }
    if (d.moved) { seek(cur, wasPlaying); return; }
    const hit = hitEvent(e.clientX, e.clientY);
    if (hit) selectEvent(hit); else seek(timeAtX(e.clientX), wasPlaying || playing);
  };
  ['pointerup', 'pointercancel'].forEach((t) => cv.addEventListener(t, endPtr));
  cv.addEventListener('pointerleave', hidePop);

  // aperçu au survol (souris) : vignette de l'événement, sinon image de l'enregistrement à cet instant
  let hoverTimer = null;
  // Cadre rouge autour du mouvement sur les vignettes (survol de la frise, événement sélectionné)
  if (window.NvrBox) { window.NvrBox.wrap($('tlpopimg'), null); window.NvrBox.wrap($('evselimg'), null); }
  const setBox = (img, bbox) => { const w = img.parentElement; if (!w || !w.classList.contains('bxwrap')) return; w.querySelectorAll('svg.bx').forEach((n) => n.remove()); const sv = window.NvrBox && window.NvrBox.svg(bbox); if (sv) w.append(sv); };
  function hidePop() { clearTimeout(hoverTimer); $('tlpop').hidden = true; }
  function hover(e) {
    clearTimeout(hoverTimer);
    hoverTimer = setTimeout(() => {
      const l = laneAtY(e.clientY), t = timeAtX(e.clientX), hit = hitEvent(e.clientX, e.clientY);
      let url = null, txt = dtfmt.format(new Date(t));
      if (hit && hit.thumb) { url = '/evenements/' + hit.id + '/vignette'; txt = typeOf(hit.type)[1] + ' · ' + tfmt.format(new Date(hit.start)); }
      else if (segAt(l, t)) url = '/rec/' + l.id + '/frame?t=' + encodeURIComponent(iso(Math.floor(t / 5000) * 5000)) + '&w=160';
      if (!url) return hidePop();
      const img = $('tlpopimg'), pop = $('tlpop'), wr = $('tlwrap').getBoundingClientRect();
      pop.style.left = Math.min(Math.max(0, e.clientX - wr.left - 85), Math.max(0, wr.width - 172)) + 'px';
      $('tlpoptxt').textContent = txt;
      setBox(img, hit && hit.thumb ? hit.bbox : null);
      img.onload = () => { pop.hidden = false; }; img.onerror = hidePop;
      if (img.dataset.u !== url) { img.dataset.u = url; img.src = url; } else pop.hidden = false;
    }, 120);
  }

  // ---- événements : sélection, saut, mode « événements seulement » ------------------------------------------------------------
  function selectEvent(ev) {
    sel = ev; $('evsel').hidden = false;
    $('evselimg').src = ev.thumb ? '/evenements/' + ev.id + '/vignette' : ''; $('evselimg').hidden = !ev.thumb; setBox($('evselimg'), ev.thumb ? ev.bbox : null);
    const cam = (CAMS.find((c) => c.id === ev.cam) || {}).name || '';
    $('evseltxt').textContent = typeOf(ev.type)[0] + ' ' + typeOf(ev.type)[1] + ' · ' + cam + ' · ' + dtfmt.format(new Date(ev.start)) + ' · ' + Math.max(1, Math.round((ev.end - ev.start) / 1000)) + ' s' + (ev.confidence ? ' · ' + ev.confidence + ' %' : '');
    seek(ev.start - PRE, true);
  }
  $('evselplay').addEventListener('click', () => { if (sel) seek(sel.start - PRE, true); });
  $('evselclose').addEventListener('click', () => { sel = null; $('evsel').hidden = true; draw(); });
  function jumpEvent(dir) {
    const evs = visibleEvents();
    const e = dir > 0 ? evs.find((x) => x.start > cur + PRE + 500) : [...evs].reverse().find((x) => x.start < cur - PRE - 500);
    if (!e) { msg(dir > 0 ? 'Aucun événement plus récent (dans les 23 h chargées).' : 'Aucun événement plus ancien (dans les 23 h chargées).'); return; }
    msg(''); selectEvent(e);
  }
  $('evnext').addEventListener('click', () => jumpEvent(1)); $('evprev').addEventListener('click', () => jumpEvent(-1));
  $('evonly').addEventListener('change', (e) => { eventsOnly = e.target.checked; if (eventsOnly) { const evs = visibleEvents(); if (!evs.some((x) => cur >= x.start - PRE && cur <= x.end + POST)) jumpEvent(1); } });
  const tf = $('typefilter');
  Object.keys(TYPES).forEach((k) => {
    const b = document.createElement('button'); b.type = 'button'; b.className = 'chip'; b.dataset.type = k; b.setAttribute('aria-pressed', 'true'); b.textContent = TYPES[k][0] + ' ' + TYPES[k][1];
    b.style.borderColor = TYPES[k][2];
    b.addEventListener('click', () => { if (filters.has(k)) filters.delete(k); else filters.add(k); b.setAttribute('aria-pressed', filters.has(k) ? 'true' : 'false'); draw(); });
    tf.appendChild(b);
  });

  // ---- lecture ----------------------------------------------------------------------------------------------------------------------
  function show(l, v) { l.active.hidden = true; v.hidden = false; l.idle = l.active; l.active = v; }
  function setSrc(v, s) { v.src = '/rec/seg/' + s.id; v.dataset.seg = s.id; }
  function seekLane(l, t, autoplay) {
    const mySeq = ++l.seq; l.preloaded = null;
    const s = segAt(l, t);
    if (!s) { l.activeSeg = null; l.loading = false; l.active.pause(); l.el.classList.add('nodata'); l.msgEl.textContent = 'Pas d\'enregistrement'; return; }
    l.el.classList.remove('nodata'); l.msgEl.textContent = ''; l.activeSeg = s;
    const v = l.active, at = Math.max(0, (t - s.start) / 1000);
    if (v.dataset.seg === String(s.id) && v.readyState >= 1) {          // même segment déjà chargé : on se contente de déplacer la lecture
      l.loading = false; v.currentTime = at; v.playbackRate = rate(); if (autoplay && speed > 0) v.play().catch(() => {}); else v.pause(); return;
    }
    l.loading = true; setSrc(v, s);
    v.onloadedmetadata = () => { if (mySeq !== l.seq) return; l.loading = false; v.currentTime = at; v.playbackRate = rate(); if (autoplay && speed > 0) v.play().catch(() => {}); else v.pause(); };
  }
  function seek(t, autoplay) {
    t = Math.min(t, Date.now());
    if (!lanes.some((l) => segAt(l, t))) {
      const nxt = nextStart(t);
      if (nxt === null) { cur = t; lanes.forEach((l) => { l.activeSeg = null; l.loading = false; l.active.pause(); l.el.classList.add('nodata'); l.msgEl.textContent = 'Pas d\'enregistrement'; }); setPlaying(false); msg('Aucun enregistrement à partir de ce moment'); draw(); return; }
      msg('Pas d\'enregistrement ici : reprise au prochain segment'); t = nxt;
    } else msg('');
    cur = t; lastTick = performance.now();
    lanes.forEach((l) => seekLane(l, t, autoplay)); setPlaying(autoplay);
    if (Math.abs(cur - fetchCenter) > 11 * HOUR) loadData();
    draw();
  }
  function setPlaying(p) { playing = p; $('play').textContent = p ? '⏸' : '▶'; }
  function pauseAll() { lanes.forEach((l) => l.active.pause()); setPlaying(false); }

  function syncLane(l, driven) {
    const s = segAt(l, cur);
    if (!s) { if (l.activeSeg) { l.activeSeg = null; l.active.pause(); l.el.classList.add('nodata'); l.msgEl.textContent = 'Pas d\'enregistrement'; } return; }
    if (l.activeSeg && l.activeSeg.id === s.id) {
      const v = l.active;
      if (!(driven && l === lanes[0]) && !l.loading && v.readyState >= 1 && Math.abs(v.currentTime - (cur - s.start) / 1000) > 0.8) v.currentTime = Math.max(0, (cur - s.start) / 1000);   // dérive : on recale
      if (v.paused && !v.ended && !l.loading && playing) v.play().catch(() => {});
      if (!l.preloaded && s.end - cur < 4000 * Math.max(1, speed)) {                                   // précharge le segment suivant
        const nx = segAfter(l, s.start); if (nx && nx.start - s.end < 2000) { l.preloaded = nx; setSrc(l.idle, nx); l.idle.preload = 'auto'; l.idle.load(); }
      }
    } else if (l.preloaded && l.preloaded.id === s.id && l.idle.readyState >= 2) {                       // bascule sans coupure visible
      const v = l.idle; v.playbackRate = rate(); v.currentTime = Math.max(0, (cur - s.start) / 1000); v.play().catch(() => {}); l.active.pause(); show(l, v);
      l.activeSeg = s; l.preloaded = null; l.el.classList.remove('nodata'); l.msgEl.textContent = '';
    } else seekLane(l, cur, true);
  }
  function tick() {
    const now = performance.now(), dt = now - lastTick; lastTick = now;
    if (scrubbing || !playing || !lanes.length) return;
    if (speed < 0) { tickBack(dt); return; }
    const p = lanes[0]; let driven = false;
    if (p.activeSeg && cur >= p.activeSeg.start - 300 && cur < p.activeSeg.end + 300) {
      if (p.loading) driven = true;                                                                    // la voie principale charge : l'horloge attend
      else if (!p.active.ended && !p.active.paused && p.active.readyState >= 3) { cur = p.activeSeg.start + p.active.currentTime * 1000; driven = true; }
      else if (!p.active.ended && !p.active.paused) driven = true;                                    // en mémoire tampon
    }
    if (!driven) cur += dt * speed;
    if (cur >= Date.now() - 800) { cur = Math.min(cur, Date.now()); pauseAll(); msg('Fin de l\'enregistrement : retour au direct possible'); draw(); return; }
    lanes.forEach((l) => syncLane(l, driven));
    if (lanes.every((l) => !l.activeSeg)) {                                                              // trou dans toutes les voies
      const nxt = nextStart(cur);
      if (nxt === null) { pauseAll(); msg('Fin des enregistrements : retour au direct possible'); }
      else if (nxt - cur > 1500) { msg('Pas d\'enregistrement entre ces deux segments'); seek(nxt, true); }
    }
    if (eventsOnly) {
      const evs = visibleEvents();
      if (!evs.some((x) => cur >= x.start - PRE && cur <= x.end + POST)) {
        const nx = evs.find((x) => x.start - PRE > cur);
        if (nx) seek(nx.start - PRE, true); else { pauseAll(); msg('Fin des événements'); }
      }
    }
    if (now - lastFetch > 30000 || Math.abs(cur - fetchCenter) > 12 * HOUR) { lastFetch = now; if (!document.hidden) loadData(); }
    draw();
  }
  /** Lecture ARRIÈRE : le lecteur HTML ne sait pas reculer ; on fait donc reculer l'horloge et on place la vidéo (en pause) à l'instant voulu, image après image. */
  const prevEnd = (t) => { const e = lanes.flatMap((l) => l.segs).filter((s) => s.end <= t).map((s) => s.end); return e.length ? Math.max(...e) : null; };
  function tickBack(dt) {
    cur += dt * speed;                                                                                  // speed < 0
    if (!lanes.some((l) => segAt(l, cur))) {                                                           // trou : on saute à la fin du segment précédent
      const pe = prevEnd(cur);
      if (pe === null) { pauseAll(); msg('Début des enregistrements'); draw(); return; }
      if (cur - pe > 1500) msg('Pas d\'enregistrement entre ces deux segments'); cur = pe - 50;
    }
    lanes.forEach((l) => {
      const s = segAt(l, cur);
      if (!s) { if (l.activeSeg) { l.activeSeg = null; l.active.pause(); l.el.classList.add('nodata'); l.msgEl.textContent = 'Pas d\'enregistrement'; } return; }
      if (!l.activeSeg || l.activeSeg.id !== s.id) { seekLane(l, cur, false); return; }                // autre segment : on le charge, en pause
      const v = l.active; if (!v.paused) v.pause();
      if (!l.loading && v.readyState >= 1 && !v.seeking) v.currentTime = Math.max(0, (cur - s.start) / 1000);
    });
    if (eventsOnly) {
      const evs = visibleEvents();
      if (!evs.some((x) => cur >= x.start - PRE && cur <= x.end + POST)) {
        const pv = evs.slice().reverse().find((x) => x.end + POST < cur);
        if (pv) seek(pv.end + POST, true); else { pauseAll(); msg('Début des événements'); }
      }
    }
    const now = performance.now();
    if (now - lastFetch > 30000 || Math.abs(cur - fetchCenter) > 12 * HOUR) { lastFetch = now; if (!document.hidden) loadData(); }
    draw();
  }
  let lastFetch = performance.now(), ready = false;
  setInterval(tick, 250);

  // ---- commandes --------------------------------------------------------------------------------------------------------------------
  $('play').addEventListener('click', () => {
    if (playing) pauseAll();
    else if (lanes.some((l) => l.activeSeg)) { lanes.forEach((l) => { if (l.activeSeg) { l.active.playbackRate = rate(); if (speed > 0) l.active.play().catch(() => {}); else l.active.pause(); } }); setPlaying(true); lastTick = performance.now(); }
    else seek(cur, true);
  });
  const jump = (ms) => seek(Math.min(Math.max(cur + ms, cur - 24 * HOUR), Date.now()), playing || lanes.some((l) => l.activeSeg));
  $('back1m').addEventListener('click', () => jump(-MIN)); $('back10').addEventListener('click', () => jump(-10000));
  $('fwd10').addEventListener('click', () => jump(10000)); $('fwd1m').addEventListener('click', () => jump(MIN));
  const step = (dir) => {
    const p = lanes[0]; if (!p || !p.activeSeg) return;
    pauseAll(); p.active.currentTime = Math.max(0, p.active.currentTime + dir * frameDt);
    setTimeout(() => { cur = p.activeSeg.start + p.active.currentTime * 1000; lanes.slice(1).forEach((l) => { const s = segAt(l, cur); if (s && l.activeSeg && l.activeSeg.id === s.id) l.active.currentTime = (cur - s.start) / 1000; }); draw(); }, 60);
  };
  $('fprev').addEventListener('click', () => step(-1)); $('fnext').addEventListener('click', () => step(1));
  $('speed').addEventListener('change', (e) => {
    const was = speed; speed = Number(e.target.value);
    lanes.forEach((l) => { l.active.playbackRate = rate(); l.idle.playbackRate = rate(); if (speed < 0) l.active.pause(); });
    if (was < 0 && speed > 0 && playing) seek(cur, true);                                              // retour à la lecture normale : on repart de l'instant courant
    lastTick = performance.now();
  });
  async function goDay(d) { pauseAll(); lanes.forEach((l) => { l.activeSeg = null; l.loading = false; l.seq++; }); level = LEVELS.length - 1; cur = Math.min(localMidnight(d), Date.now()); msg(''); draw(); await loadData(); }
  $('day').addEventListener('change', (e) => { if (e.target.value) goDay(e.target.value); });
  $('dprev').addEventListener('click', () => goDay(addDays(dayStr(cur), -1))); $('dnext').addEventListener('click', () => goDay(addDays(dayStr(cur), 1)));
  $('today').addEventListener('click', () => goDay(dayStr(Date.now())));
  window.addEventListener('resize', draw);

  // ---- extrait, instantané, signets, conservation ----------------------------------------------------------------------------------------
  const range = () => (markIn !== null && markOut !== null && markOut > markIn) ? [markIn, markOut] : [Math.max(0, cur - 30000), Math.min(Date.now(), cur + 30000)];
  $('markin').addEventListener('click', () => { markIn = cur; if (markOut !== null && markOut <= markIn) markOut = null; draw(); });
  $('markout').addEventListener('click', () => { markOut = cur; if (markIn !== null && markIn >= markOut) markIn = null; draw(); });
  $('markclear').addEventListener('click', () => { markIn = markOut = null; draw(); });
  $('snap').addEventListener('click', async () => {
    const l = lanes[0]; actmsg('Préparation de l\'instantané…');
    const r = await fetch('/rec/' + l.id + '/instantane?t=' + encodeURIComponent(iso(cur)), { credentials: 'same-origin' });
    if (!r.ok) { actmsg(r.status === 404 ? 'Aucun enregistrement à cet instant.' : 'Instantané impossible.'); return; }
    const a = document.createElement('a'); a.href = URL.createObjectURL(await r.blob()); a.download = 'instantane-' + l.name.replace(/[^\w-]+/g, '_') + '-' + iso(cur).replace(/[:.]/g, '') + '.jpg';
    document.body.appendChild(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(a.href), 5000); actmsg('Instantané téléchargé.');
  });
  $('export').addEventListener('click', async () => {
    const l = lanes[0], [a, b] = range(); actmsg('Export demandé…');
    const r = await post('/rec/' + l.id + '/exports', { from: iso(a), to: iso(b) });
    if (r.status !== 202) { actmsg(r.status === 429 ? 'Deux exports sont déjà en cours.' : (r.data.message || 'Export refusé.')); return; }
    for (let i = 0; i < 400; i++) {
      await new Promise((ok) => setTimeout(ok, 1500));
      const s = await getJson('/rec/exports/' + r.data.id); if (!s) { actmsg('Suivi de l\'export impossible.'); return; }
      if (s.status === 'failed') { actmsg('Export échoué : ' + (s.error || 'erreur')); return; }
      if (s.status === 'done') {
        const link = document.createElement('a'); link.href = '/rec/exports/' + r.data.id + '/fichier'; link.textContent = 'Télécharger l\'extrait (' + (s.size / 1048576).toFixed(1) + ' Mo, disponible 24 h)'; link.style.color = '#7fb7ff';
        $('actmsg').replaceChildren(link); return;
      }
      actmsg('Assemblage de l\'extrait…');
    }
  });
  const lockRange = async (locked) => {
    const l = lanes[0], [a, b] = range(); const r = await post('/rec/' + l.id + '/verrou', { from: iso(a), to: iso(b), locked });
    actmsg(r.status === 200 ? (locked ? 'Plage conservée : elle ne sera pas purgée' + (r.data.events ? ' (' + r.data.events + ' événement' + (r.data.events > 1 ? 's' : '') + ' verrouillé' + (r.data.events > 1 ? 's' : '') + ' avec elle).' : '.') : 'Plage libérée (les segments liés à un événement conservé restent protégés).') : 'Opération refusée.');
    await loadData();
  };
  $('lock').addEventListener('click', () => lockRange(true)); $('unlock').addEventListener('click', () => lockRange(false));
  $('bmadd').addEventListener('click', async () => {
    const label = $('bmlabel').value.trim(); if (!label) { actmsg('Donnez un nom au signet.'); return; }
    const r = await post('/rec/' + lanes[0].id + '/signets', { at: iso(cur), label });
    if (r.status === 201) { $('bmlabel').value = ''; actmsg('Signet ajouté.'); await loadData(); } else actmsg('Signet refusé.');
  });

  // état initial : caméra(s) demandée(s), jour courant, dernier enregistrement disponible
  (async () => {
    const q = new URLSearchParams(location.search);
    const want = (q.get('cams') || q.get('camera') || '').split(',').map(Number).filter((id) => CAMS.some((c) => c.id === id)).slice(0, MAX_LANES);
    setLanes(want.length ? want : [CAMS[0].id]);
    if (q.get('t')) { const ms = Date.parse(q.get('t')); if (!isNaN(ms)) cur = Math.min(ms, Date.now()); }
    await loadData();
    const p = lanes[0];
    const covered = () => lanes.some((l) => segAt(l, cur));
    if (q.get('t') && !covered() && Date.now() - cur < 3 * MIN) {
      // Lien d'une notification ouvert très tôt : le segment d'une minute qui contient cet instant n'est indexé qu'à sa fermeture (au plus ~1 min plus tard).
      level = 3; draw(); ready = true;
      for (let i = 0; i < 30 && !covered(); i++) { msg('Enregistrement de cet instant en cours d\'écriture : lecture automatique dans quelques secondes… (' + (30 - i) * 4 + ' s au plus)'); await new Promise((ok) => setTimeout(ok, 4000)); await loadData(); }
      if (covered()) seek(cur, true); else msg('Cet instant n\'est pas (ou pas encore) enregistré : vérifiez le mode d\'enregistrement de la caméra.');
    }
    else if (!lanes.some((l) => l.segs.length)) msg('Aucun enregistrement disponible');
    else if (q.get('t')) seek(cur, true);
    else { const last = Math.max(...lanes.filter((l) => l.segs.length).map((l) => l.segs[l.segs.length - 1].start)); level = LEVELS.length - 1; seek(Math.max(last, cur - 5 * MIN), false); }
    void p; ready = true;
  })();
  /** Position à l'écran (coordonnées client) d'un instant sur la voie `i` : sert aux essais automatiques. */
  const pointOf = (ms, i) => { const g = geom(); return { x: g.r.left + ((ms - g.w0) / (g.w1 - g.w0)) * g.w, y: g.r.top + AXIS + (i || 0) * ROW + ROW / 2 }; };
  window.NvrPlayback = { seek, selectEvent, zoom, pointOf, eventsList: () => visibleEvents().map((e) => ({ id: e.id, cam: e.cam, start: e.start, end: e.end, type: e.type })), get state() { const p = lanes[0]; return { ready, cur, segs: p ? p.segs.length : 0, playing, speed, level, lanes: lanes.length, activeSeg: p && p.activeSeg && p.activeSeg.id, events: visibleEvents().length, marks: p ? p.marks.length : 0, laneSegs: lanes.map((l) => l.activeSeg && l.activeSeg.id), laneClock: lanes.map((l) => l.activeSeg ? l.activeSeg.start + l.active.currentTime * 1000 : null) }; } };
})();
