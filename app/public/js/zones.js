'use strict';
/* Éditeur de zones surveillées et de masques de la détection de mouvement : FORMES LIBRES.
   On pose des points sur l'image ; ils se relient par des lignes et la forme se referme sur le premier point. Chaque point se déplace ensuite au doigt ou à la souris.
   Coordonnées enregistrées en fractions de l'image [[x, y], …] (0 à 1) : elles ne dépendent ni de la résolution ni du flux. Les anciens rectangles [x, y, l, h] sont chargés comme des formes à quatre points. */
(function () {
  const dlg = document.getElementById('zoned');
  if (!dlg) return;
  const $ = (id) => document.getElementById(id);
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const cv = $('zcv'), ctx = cv.getContext('2d'), img = $('zimg');
  const MAX_SHAPES = 16, MAX_POINTS = 32, MIN_AREA = 0.0004, HIT_PX = 16, CLOSE_PX = 18;
  const COLORS = { zone: ['#2ecc71', 'rgba(46,204,113,.22)'], mask: ['#ff4d4d', 'rgba(255,77,77,.35)'] };
  let box = null, zones = [], masks = [], mode = 'zone';
  let drawing = null;                 // { pts: [[x, y], …] } : forme en cours de tracé
  let hover = null;                   // dernière position du pointeur (trait élastique)
  let sel = null;                     // { kind, i, v } : forme (et point) sélectionnés
  let drag = null;                    // { kind, i, v } : point en cours de déplacement
  const list = (k) => (k === 'zone' ? zones : masks);
  const clamp = (v) => Math.min(1, Math.max(0, v));
  const r4 = (v) => Math.round(v * 10000) / 10000;

  // ---- géométrie ---------------------------------------------------------------------------------------------------------------------------------------
  const area = (p) => { let s = 0; p.forEach((a, i) => { const b = p[(i + 1) % p.length]; s += a[0] * b[1] - b[0] * a[1]; }); return Math.abs(s) / 2; };
  const inside = (p, x, y) => { let c = false; for (let i = 0, j = p.length - 1; i < p.length; j = i++) if ((p[i][1] > y) !== (p[j][1] > y) && x < (p[j][0] - p[i][0]) * (y - p[i][1]) / (p[j][1] - p[i][1]) + p[i][0]) c = !c; return c; };
  const ccw = (a, b, c) => (c[1] - a[1]) * (b[0] - a[0]) - (b[1] - a[1]) * (c[0] - a[0]);
  const segCross = (a, b, c, d) => { const d1 = ccw(a, b, c), d2 = ccw(a, b, d), d3 = ccw(c, d, a), d4 = ccw(c, d, b); return ((d1 > 0) !== (d2 > 0)) && ((d3 > 0) !== (d4 > 0)) && d1 !== 0 && d2 !== 0 && d3 !== 0 && d4 !== 0; };
  /** Les lignes d'une forme ne doivent pas se croiser (une forme « en nœud papillon » aurait un trou là où elle se coupe). */
  function crosses(p) {
    const n = p.length;
    for (let i = 0; i < n; i++) for (let j = i + 1; j < n; j++) {
      if (j === i + 1 || (i === 0 && j === n - 1)) continue;                       // arêtes voisines : elles se touchent forcément
      if (segCross(p[i], p[(i + 1) % n], p[j], p[(j + 1) % n])) return true;
    }
    return false;
  }
  const bad = (p) => crosses(p) || area(p) < MIN_AREA;
  const toPoly = (s) => (s.length === 4 && s.every((v) => typeof v === 'number')
    ? (() => { const [x, y, w, h] = s; const w2 = Math.min(w, 1 - x), h2 = Math.min(h, 1 - y); return [[x, y], [x + w2, y], [x + w2, y + h2], [x, y + h2]]; })()
    : s.map((p) => [Number(p[0]), Number(p[1])]));
  const px = (p) => [p[0] * cv.width, p[1] * cv.height];
  const near = (p, e, r) => { const [a, b] = px(p), [c, d] = px(e); return Math.hypot(a - c, b - d) <= r; };
  const pos = (e) => { const r = cv.getBoundingClientRect(); return [clamp((e.clientX - r.left) / r.width), clamp((e.clientY - r.top) / r.height)]; };

  // ---- dessin ------------------------------------------------------------------------------------------------------------------------------------------
  function shape(p, kind, label, opts) {
    const o = opts || {}; const w = cv.width, h = cv.height;
    ctx.beginPath(); p.forEach((q, i) => { const [x, y] = px(q); if (i) ctx.lineTo(x, y); else ctx.moveTo(x, y); }); if (!o.open) ctx.closePath();
    if (!o.open) { ctx.fillStyle = COLORS[kind][1]; ctx.fill(); }
    ctx.strokeStyle = o.bad ? '#ffb020' : COLORS[kind][0]; ctx.lineWidth = o.sel ? 3 : 2; ctx.setLineDash(o.bad || o.open ? [6, 5] : []); ctx.stroke(); ctx.setLineDash([]);
    if (label && p.length) { const cx = p.reduce((s, q) => s + q[0], 0) / p.length, cy = p.reduce((s, q) => s + q[1], 0) / p.length; ctx.fillStyle = '#fff'; ctx.strokeStyle = '#000a'; ctx.lineWidth = 3; ctx.strokeText(label, cx * w - 18, cy * h); ctx.fillText(label, cx * w - 18, cy * h); }
    p.forEach((q, i) => {
      const [x, y] = px(q); const isSel = sel && o.ref && sel.kind === o.ref.kind && sel.i === o.ref.i && sel.v === i;
      ctx.beginPath(); ctx.arc(x, y, isSel ? 8 : (o.sel || o.open ? 6 : 4), 0, Math.PI * 2);
      ctx.fillStyle = isSel ? '#fff' : (o.open && i === 0 && p.length >= 3 ? '#fff' : COLORS[kind][0]); ctx.fill(); ctx.lineWidth = 1.5; ctx.strokeStyle = '#000c'; ctx.stroke();
    });
  }
  function paint() {
    const w = cv.width = cv.clientWidth, h = cv.height = cv.clientHeight;
    ctx.clearRect(0, 0, w, h); ctx.font = '12px system-ui';
    zones.forEach((p, i) => shape(p, 'zone', 'Zone ' + (i + 1), { bad: bad(p), sel: sel && sel.kind === 'zone' && sel.i === i, ref: { kind: 'zone', i } }));
    masks.forEach((p, i) => shape(p, 'mask', 'Masque ' + (i + 1), { bad: bad(p), sel: sel && sel.kind === 'mask' && sel.i === i, ref: { kind: 'mask', i } }));
    if (drawing) {
      const pts = hover && drawing.pts.length ? drawing.pts.concat([hover]) : drawing.pts;
      if (pts.length > 1) shape(pts, mode, null, { open: true }); else if (pts.length === 1) shape(pts, mode, null, { open: true });
      if (drawing.pts.length >= 3) { const [x, y] = px(drawing.pts[0]); ctx.beginPath(); ctx.arc(x, y, CLOSE_PX / 2 + 3, 0, Math.PI * 2); ctx.strokeStyle = '#fff'; ctx.lineWidth = 2; ctx.stroke(); }
    }
    const nbad = zones.concat(masks).filter(bad).length;
    $('zcount').textContent = zones.length + ' zone(s) surveillée(s) · ' + masks.length + ' masque(s)' + (zones.length ? ' — seules les zones sont analysées' : ' — toute l\'image est analysée (hors masques)')
      + (nbad ? ' — ⚠ ' + nbad + ' forme(s) à corriger (lignes qui se croisent ou forme trop petite) : déplacez un point.' : '');
    $('zsave').disabled = nbad > 0;
    $('zdraw').setAttribute('aria-pressed', drawing ? 'true' : 'false'); $('zdraw').textContent = drawing ? '✎ Tracé en cours…' : '✎ Tracer une forme';
    $('zshut').disabled = !drawing || drawing.pts.length < 3;
    $('zundo').textContent = drawing ? 'Annuler le dernier point' : 'Annuler la dernière forme';
    $('zdelshape').disabled = !sel; $('zdelpt').disabled = !(sel && sel.v != null && list(sel.kind)[sel.i].length > 3);
    cv.style.cursor = drawing ? 'crosshair' : (drag ? 'grabbing' : 'default');
    renderList();
  }
  function renderList() {
    const box2 = $('zlist'); box2.replaceChildren();
    [['zone', 'Zone', zones], ['mask', 'Masque', masks]].forEach(([k, name, arr]) => arr.forEach((p, i) => {
      const row = document.createElement('div'); row.className = 'row'; row.style.cssText = 'gap:.4rem;align-items:center;margin:.1rem 0';
      const dot = document.createElement('span'); dot.style.cssText = 'width:.7rem;height:.7rem;border-radius:50%;display:inline-block;background:' + COLORS[k][0];
      const t = document.createElement('span'); t.textContent = name + ' ' + (i + 1) + ' · ' + p.length + ' points'; t.className = bad(p) ? 'err' : 'muted';
      const sb = document.createElement('button'); sb.type = 'button'; sb.className = 'sec sm'; sb.style.margin = '0'; sb.textContent = 'Choisir'; sb.addEventListener('click', () => { sel = { kind: k, i, v: null }; drawing = null; paint(); });
      const db = document.createElement('button'); db.type = 'button'; db.className = 'sec sm'; db.style.margin = '0'; db.textContent = 'Supprimer'; db.addEventListener('click', () => { arr.splice(i, 1); sel = null; paint(); });
      row.append(dot, t, sb, db); box2.append(row);
    }));
  }
  const say = (t) => { $('zmsg').textContent = t; };

  // ---- tracé ---------------------------------------------------------------------------------------------------------------------------------------------
  function closeShape() {
    if (!drawing || drawing.pts.length < 3) { say('Il faut au moins 3 points.'); return; }
    const p = drawing.pts.map((q) => [r4(q[0]), r4(q[1])]);
    if (area(p) < MIN_AREA) { say('Forme trop petite : placez les points plus loin les uns des autres.'); return; }
    if (crosses(p)) { say('Les lignes se croisent : annulez le dernier point et placez-le ailleurs.'); return; }
    if (list(mode).length >= MAX_SHAPES) { say('Nombre maximal de formes atteint (' + MAX_SHAPES + ').'); return; }
    list(mode).push(p); sel = { kind: mode, i: list(mode).length - 1, v: null }; drawing = null; hover = null; say(''); paint();
  }
  function addPoint(q) {
    const pts = drawing.pts;
    if (pts.length >= 3 && near(q, pts[0], CLOSE_PX)) { closeShape(); return; }                  // on retouche le premier point : la forme se referme
    if (pts.length && near(q, pts[pts.length - 1], 6)) return;                                    // deux touches au même endroit : une seule
    const last = pts[pts.length - 1];
    for (let i = 0; i < pts.length - 2; i++) if (segCross(pts[i], pts[i + 1], last, q)) { say('Ce point ferait croiser les lignes : placez-le ailleurs.'); return; }
    pts.push(q); say(pts.length >= 3 ? 'Touchez le premier point (cerclé) ou « Fermer la forme » pour terminer.' : '');
    if (pts.length >= MAX_POINTS) closeShape();
  }
  function hitVertex(e) {
    const q = pos(e);
    for (const [kind, arr] of [['zone', zones], ['mask', masks]]) for (let i = arr.length - 1; i >= 0; i--) for (let v = 0; v < arr[i].length; v++) if (near(arr[i][v], q, HIT_PX)) return { kind, i, v };
    return null;
  }
  function hitShape(q) {
    for (const [kind, arr] of [['mask', masks], ['zone', zones]]) for (let i = arr.length - 1; i >= 0; i--) if (inside(arr[i], q[0], q[1])) return { kind, i, v: null };
    return null;
  }
  function hitEdge(q) {
    for (const [kind, arr] of [['zone', zones], ['mask', masks]]) for (let i = 0; i < arr.length; i++) {
      const p = arr[i];
      for (let v = 0; v < p.length; v++) {
        const a = px(p[v]), b = px(p[(v + 1) % p.length]), c = px(q); const dx = b[0] - a[0], dy = b[1] - a[1]; const L = dx * dx + dy * dy || 1;
        const t = Math.max(0, Math.min(1, ((c[0] - a[0]) * dx + (c[1] - a[1]) * dy) / L));
        if (Math.hypot(a[0] + t * dx - c[0], a[1] + t * dy - c[1]) <= 10) return { kind, i, v };
      }
    }
    return null;
  }

  cv.addEventListener('pointerdown', (e) => {
    cv.setPointerCapture(e.pointerId); const q = pos(e);
    if (drawing) { addPoint(q); paint(); return; }
    const hv = hitVertex(e);
    if (hv) { sel = hv; drag = { ...hv, moved: false }; paint(); return; }
    sel = hitShape(q); paint();
  });
  cv.addEventListener('pointermove', (e) => {
    const q = pos(e);
    if (drawing) { hover = q; paint(); return; }
    if (!drag) return;
    const p = list(drag.kind)[drag.i]; p[drag.v] = [r4(q[0]), r4(q[1])]; drag.moved = true; paint();
  });
  const up = () => { if (drag) { drag = null; paint(); } };
  ['pointerup', 'pointercancel'].forEach((t) => cv.addEventListener(t, up));
  cv.addEventListener('pointerleave', () => { if (drawing) { hover = null; paint(); } });
  cv.addEventListener('dblclick', (e) => {                                                              // double touche sur un côté : ajoute un point à cet endroit
    if (drawing) return;
    const q = pos(e), ed = hitEdge(q); if (!ed) return;
    const p = list(ed.kind)[ed.i]; if (p.length >= MAX_POINTS) { say('Nombre maximal de points atteint (' + MAX_POINTS + ').'); return; }
    p.splice(ed.v + 1, 0, [r4(q[0]), r4(q[1])]); sel = { kind: ed.kind, i: ed.i, v: ed.v + 1 }; paint();
  });

  const setMode = (m) => { mode = m; $('zmodezone').setAttribute('aria-pressed', m === 'zone' ? 'true' : 'false'); $('zmodemask').setAttribute('aria-pressed', m === 'mask' ? 'true' : 'false'); if (drawing) paint(); };
  $('zmodezone').addEventListener('click', () => setMode('zone')); $('zmodemask').addEventListener('click', () => setMode('mask'));
  $('zdraw').addEventListener('click', () => { if (drawing) { drawing = null; hover = null; say(''); } else { drawing = { pts: [] }; sel = null; say('Touchez l\'image pour poser le premier point, puis les suivants.'); } paint(); });
  $('zshut').addEventListener('click', closeShape);
  $('zrect').addEventListener('click', () => {
    if (list(mode).length >= MAX_SHAPES) { say('Nombre maximal de formes atteint (' + MAX_SHAPES + ').'); return; }
    const n = list(mode).length % 4 * 0.04; list(mode).push([[.3 + n, .3 + n], [.7 + n, .3 + n], [.7 + n, .7 + n], [.3 + n, .7 + n]]); sel = { kind: mode, i: list(mode).length - 1, v: null }; drawing = null; say('Déplacez les coins ; double-touchez un côté pour ajouter un point.'); paint();
  });
  $('zundo').addEventListener('click', () => { if (drawing) { drawing.pts.pop(); } else { list(mode).pop(); sel = null; } paint(); });
  $('zdelshape').addEventListener('click', () => { if (sel) { list(sel.kind).splice(sel.i, 1); sel = null; paint(); } });
  $('zdelpt').addEventListener('click', () => { if (sel && sel.v != null) { const p = list(sel.kind)[sel.i]; if (p.length > 3) { p.splice(sel.v, 1); sel.v = null; paint(); } } });
  $('zclear').addEventListener('click', () => { zones = []; masks = []; sel = null; drawing = null; paint(); });
  $('zclose').addEventListener('click', () => { dlg.hidden = true; img.removeAttribute('src'); drawing = null; });
  document.addEventListener('keydown', (e) => {
    if (dlg.hidden) return;
    if (e.key === 'Escape') { if (drawing) { drawing = null; hover = null; paint(); } else { dlg.hidden = true; } }
    else if (e.key === 'Enter' && drawing) closeShape();
    else if ((e.key === 'Delete' || e.key === 'Backspace') && sel && !drawing && document.activeElement === document.body) { $(sel.v != null && list(sel.kind)[sel.i].length > 3 ? 'zdelpt' : 'zdelshape').click(); }
  });
  window.addEventListener('resize', () => { if (!dlg.hidden) paint(); });

  $('zsave').addEventListener('click', async () => {
    if (drawing) { say('Terminez ou annulez la forme en cours avant d\'enregistrer.'); return; }
    if (zones.concat(masks).some(bad)) { say('Une forme est à corriger (lignes qui se croisent ou trop petite).'); return; }
    say('Enregistrement…');
    const body = { enabled: box.querySelector('.js-det-on').checked, sensitivity: Number(box.querySelector('.js-det-sens').value), pre_s: Number(box.querySelector('.js-det-pre').value), post_s: Number(box.querySelector('.js-det-post').value), zones, masks };
    const r = await fetch('/cameras/' + box.dataset.id + '/detection', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify(body), credentials: 'same-origin' });
    if (r.ok) { box.dataset.zones = JSON.stringify(zones); box.dataset.masks = JSON.stringify(masks); say('Enregistré.'); box.querySelector('.js-detmsg').textContent = 'zones enregistrées'; setTimeout(() => { dlg.hidden = true; }, 600); }
    else say('Valeurs refusées.');
  });

  document.querySelectorAll('.js-zones').forEach((b) => b.addEventListener('click', () => {
    box = document.querySelector('.js-detbox[data-id="' + b.dataset.id + '"]');
    const load = (s) => { try { return JSON.parse(s || '[]').filter((x) => Array.isArray(x)).map(toPoly).filter((p) => p.length >= 3 && p.every((q) => q.every(Number.isFinite))); } catch (e) { return []; } };
    zones = load(box.dataset.zones); masks = load(box.dataset.masks); sel = null; drawing = null; hover = null; drag = null;
    $('zname').textContent = b.dataset.name; say('Chargement de l\'image…'); setMode('zone'); dlg.hidden = false;
    img.onload = () => { say(''); paint(); };
    img.onerror = () => { say('Image de la caméra indisponible : vous pouvez tout de même dessiner sur un fond neutre.'); paint(); };
    img.src = '/cameras/' + b.dataset.id + '/apercu?ts=' + Date.now();
    paint();
  }));
  window.NvrZones = { get state() { return { zones, masks }; }, get drawing() { return !!drawing; }, get drawingPoints() { return drawing ? drawing.pts.length : null; } };
})();
