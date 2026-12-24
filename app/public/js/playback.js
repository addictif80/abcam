'use strict';
/* Relecture : segments MP4 d'une minute enchaînés sur deux éléments <video> (le suivant est préchargé), chronologie du jour. Heures UTC en base, affichage en heure locale. */
(function () {
  const root = document.getElementById('pb');
  if (!root || !document.getElementById('tl')) return;
  const $ = (id) => document.getElementById(id);
  const TZ = root.dataset.tz;
  const MIN = 60000;
  const tfmt = new Intl.DateTimeFormat('fr-FR', { timeZone: TZ, hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23' });
  const hfmt = new Intl.DateTimeFormat('fr-FR', { timeZone: TZ, hour: '2-digit', hourCycle: 'h23' });
  const parts = (ms) => Object.fromEntries(new Intl.DateTimeFormat('en-CA', { timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23' }).formatToParts(new Date(ms)).map((p) => [p.type, p.value]));
  const dayStr = (ms) => { const p = parts(ms); return p.year + '-' + p.month + '-' + p.day; };
  const offsetAt = (ms) => { const p = parts(ms); return Date.UTC(+p.year, +p.month - 1, +p.day, +p.hour, +p.minute, +p.second) - Math.floor(ms / 1000) * 1000; };
  /** Minuit LOCAL d'un jour « AAAA-MM-JJ » en ms UTC (gère les journées de 23 h et 25 h). */
  function localMidnight(str) {
    const [y, m, d] = str.split('-').map(Number); const guess = Date.UTC(y, m - 1, d);
    let t = guess - offsetAt(guess); t = guess - offsetAt(t); return t;
  }
  const addDays = (str, n) => { const [y, m, d] = str.split('-').map(Number); return dayStr(Date.UTC(y, m - 1, d + n, 12)); };

  let cam = Number($('cam').value), day = dayStr(Date.now()), t0 = 0, t1 = 0, segs = [], cur = Date.now(), playing = false, speed = 1, frameDt = 1 / 15;
  let active = $('pv0'), idle = $('pv1'), activeSeg = null, preloaded = null, scrubbing = false, loadSeq = 0;

  async function getJson(url) { const r = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' }); return r.ok ? r.json() : null; }
  const msg = (t) => { $('pbmsg').textContent = t || ''; };

  async function loadDay(keepCur) {
    t0 = localMidnight(day); t1 = localMidnight(addDays(day, 1));
    const r = await getJson('/rec/' + cam + '/range?from=' + encodeURIComponent(new Date(t0).toISOString()) + '&to=' + encodeURIComponent(new Date(t1).toISOString()));
    segs = r ? r.segments.map((s) => ({ id: s.id, start: Date.parse(s.start), end: Date.parse(s.end), locked: s.locked })) : [];
    if (!keepCur) cur = Math.min(Math.max(cur, t0), t1 - 1);
    const total = segs.reduce((a, s) => a + (Math.min(s.end, t1) - Math.max(s.start, t0)), 0);
    $('cover').textContent = segs.length ? Math.round(total / MIN) + ' min enregistrées' : 'Aucun enregistrement ce jour';
    draw();
  }

  // ---- chronologie -------------------------------------------------------------------------------------------------
  const cv = $('tl'), ctx = cv.getContext('2d');
  function draw() {
    const dpr = window.devicePixelRatio || 1, w = cv.clientWidth, h = cv.clientHeight;
    if (cv.width !== Math.round(w * dpr)) { cv.width = Math.round(w * dpr); cv.height = Math.round(h * dpr); }
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0); ctx.clearRect(0, 0, w, h);
    const x = (t) => ((t - t0) / (t1 - t0)) * w;
    ctx.fillStyle = '#2f7dd1';
    segs.forEach((s) => { const a = x(Math.max(s.start, t0)), b = x(Math.min(s.end, t1)); ctx.fillRect(a, 18, Math.max(1, b - a), h - 36); });
    ctx.fillStyle = '#9fb0c0'; ctx.font = '11px system-ui'; ctx.strokeStyle = '#ffffff22';
    for (let t = t0; t < t1; t += 60 * MIN) { const xx = x(t); ctx.beginPath(); ctx.moveTo(xx, 14); ctx.lineTo(xx, h - 14); ctx.stroke(); }
    const step = w < 500 ? 4 : 2;
    for (let i = 0, t = t0; t < t1; t += 60 * MIN, i++) if (i % step === 0) ctx.fillText(hfmt.format(new Date(t)) + 'h', x(t) + 2, 11);
    ctx.fillStyle = '#ff4d4d'; ctx.fillRect(x(cur) - 1, 0, 2, h);
    $('clock').textContent = tfmt.format(new Date(cur));
  }
  const timeAt = (e) => { const r = cv.getBoundingClientRect(); return t0 + Math.min(1, Math.max(0, (e.clientX - r.left) / r.width)) * (t1 - t0); };
  cv.addEventListener('pointerdown', (e) => { scrubbing = true; cv.setPointerCapture(e.pointerId); cur = timeAt(e); draw(); });
  cv.addEventListener('pointermove', (e) => { if (scrubbing) { cur = timeAt(e); draw(); } });
  const endScrub = (e) => { if (!scrubbing) return; scrubbing = false; seek(timeAt(e), true); };
  ['pointerup', 'pointercancel'].forEach((t) => cv.addEventListener(t, endScrub));

  // ---- lecture --------------------------------------------------------------------------------------------------------
  const segAt = (t) => segs.find((s) => s.start <= t && t < s.end);
  const segAfter = (t) => segs.find((s) => s.start > t);
  function show(v) { active.hidden = true; v.hidden = false; active = v; idle = v === $('pv0') ? $('pv1') : $('pv0'); }
  function setSrc(v, s) { v.src = '/rec/seg/' + s.id; v.dataset.seg = s.id; }

  function seek(t, autoplay) {
    const mySeq = ++loadSeq; preloaded = null;
    let s = segAt(t);
    if (!s) { s = segAfter(t); if (!s) { cur = t; msg('Aucun enregistrement à partir de ce moment'); active.pause(); setPlaying(false); draw(); return; } msg('Pas d\'enregistrement ici : reprise au prochain segment'); t = s.start; } else msg('');
    cur = t; activeSeg = s; draw();
    const v = active; setSrc(v, s);
    v.onloadedmetadata = () => { if (mySeq !== loadSeq) return; v.currentTime = Math.max(0, (t - s.start) / 1000); v.playbackRate = speed; if (autoplay) v.play().catch(() => {}); };
    setPlaying(autoplay);
  }
  function setPlaying(p) { playing = p; $('play').textContent = p ? '⏸' : '▶'; }

  function goNext() {
    // contigu et déjà préchargé ? bascule sans coupure visible ; sinon charge le suivant.
    const nxt = segAfter(activeSeg.start); if (!nxt) { active.pause(); setPlaying(false); msg('Fin des enregistrements — retour au direct possible'); return; }
    if (preloaded && preloaded.id === nxt.id && idle.dataset.seg === String(nxt.id) && idle.readyState >= 2) {
      const v = idle; v.playbackRate = speed; v.currentTime = 0; v.play().catch(() => {}); active.pause(); show(v); activeSeg = nxt; preloaded = null; msg(nxt.start - segs[segs.indexOf(nxt) - 1].end > 2000 ? 'Pas d\'enregistrement entre ces deux segments' : '');
    } else seek(nxt.start, true);
  }
  setInterval(() => {                      // suivi de la lecture (4 fois par seconde)
    if (!activeSeg || scrubbing) return;
    if (!active.paused || playing) {
      cur = activeSeg.start + active.currentTime * 1000; draw();
      if (cur >= activeSeg.end - 40 || active.ended) goNext();
      else if (!preloaded && activeSeg.end - cur < 4000 * Math.max(1, speed)) {   // précharge le segment suivant
        const nxt = segAfter(activeSeg.start); if (nxt) { preloaded = nxt; setSrc(idle, nxt); idle.preload = 'auto'; idle.load(); }
      }
    }
  }, 250);
  if ('requestVideoFrameCallback' in HTMLVideoElement.prototype) {      // durée réelle d'une image : pour l'avance image par image
    const arm = (v) => { let last = null; const cb = (now, meta) => { if (last !== null && meta.mediaTime > last && meta.mediaTime - last < 0.5) frameDt = meta.mediaTime - last; last = meta.mediaTime; v.requestVideoFrameCallback(cb); }; v.requestVideoFrameCallback(cb); };
    arm($('pv0')); arm($('pv1'));
  }

  // ---- commandes --------------------------------------------------------------------------------------------------------
  $('play').addEventListener('click', () => {
    if (playing) { active.pause(); setPlaying(false); } else if (activeSeg) { active.playbackRate = speed; active.play().catch(() => {}); setPlaying(true); } else seek(cur, true);
  });
  const jump = (ms) => seek(Math.min(Math.max(cur + ms, t0), t1 - 1), playing || !!activeSeg);
  $('back1m').addEventListener('click', () => jump(-MIN)); $('back10').addEventListener('click', () => jump(-10000));
  $('fwd10').addEventListener('click', () => jump(10000)); $('fwd1m').addEventListener('click', () => jump(MIN));
  const step = (dir) => { if (!activeSeg) return; active.pause(); setPlaying(false); active.currentTime = Math.max(0, active.currentTime + dir * frameDt); setTimeout(() => { cur = activeSeg.start + active.currentTime * 1000; draw(); }, 60); };
  $('fprev').addEventListener('click', () => step(-1)); $('fnext').addEventListener('click', () => step(1));
  $('speed').addEventListener('change', (e) => { speed = Number(e.target.value); active.playbackRate = speed; idle.playbackRate = speed; });
  $('cam').addEventListener('change', async (e) => { cam = Number(e.target.value); activeSeg = null; await loadDay(); setDayInput(); });
  const setDayInput = () => { $('day').value = day; };
  async function goDay(d) { day = d; setDayInput(); activeSeg = null; active.pause(); setPlaying(false); cur = t0 = localMidnight(day); await loadDay(); }
  $('day').addEventListener('change', (e) => { if (e.target.value) goDay(e.target.value); });
  $('dprev').addEventListener('click', () => goDay(addDays(day, -1))); $('dnext').addEventListener('click', () => goDay(addDays(day, 1)));
  $('today').addEventListener('click', () => { cur = Date.now(); goDay(dayStr(Date.now())); });
  window.addEventListener('resize', draw);
  setInterval(() => { if (dayStr(Date.now()) === day && !document.hidden) loadDay(true); }, 30000);   // le jour en cours se prolonge

  // état initial : jour courant, dernier enregistrement disponible
  (async () => {
    const q = new URLSearchParams(location.search);
    if (q.get('camera') && [...$('cam').options].some((o) => o.value === q.get('camera'))) { $('cam').value = q.get('camera'); cam = Number(q.get('camera')); }
    if (q.get('t')) { const ms = Date.parse(q.get('t')); if (!isNaN(ms)) { cur = ms; day = dayStr(ms); } }
    setDayInput(); await loadDay(true);
    if (!segs.length) { msg('Aucun enregistrement aujourd\'hui'); } else if (q.get('t')) seek(cur, true); else seek(Math.max(segs[segs.length - 1].start, cur - 5 * MIN), false);
  })();
  window.NvrPlayback = { seek, get state() { return { cur, segs: segs.length, playing, speed, activeSeg: activeSeg && activeSeg.id }; } };
})();
