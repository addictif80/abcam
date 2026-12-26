'use strict';
/* Éditeur de zones surveillées et de masques de la détection de mouvement : rectangles dessinés au doigt ou à la souris sur une image de la caméra.
   Coordonnées enregistrées en fractions de l'image [x, y, largeur, hauteur] (0 à 1) : elles ne dépendent ni de la résolution ni du flux. */
(function () {
  const dlg = document.getElementById('zoned');
  if (!dlg) return;
  const $ = (id) => document.getElementById(id);
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const cv = $('zcv'), ctx = cv.getContext('2d'), img = $('zimg');
  let box = null, zones = [], masks = [], mode = 'zone', drawing = null;
  const COLORS = { zone: ['#2ecc71', 'rgba(46,204,113,.22)'], mask: ['#ff4d4d', 'rgba(255,77,77,.35)'] };
  const clamp = (v) => Math.min(1, Math.max(0, v));

  function paint() {
    const w = cv.width = cv.clientWidth, h = cv.height = cv.clientHeight;
    ctx.clearRect(0, 0, w, h); ctx.lineWidth = 2; ctx.font = '12px system-ui';
    const one = (r, kind, label) => { const [x, y, rw, rh] = r; ctx.fillStyle = COLORS[kind][1]; ctx.strokeStyle = COLORS[kind][0]; ctx.fillRect(x * w, y * h, rw * w, rh * h); ctx.strokeRect(x * w, y * h, rw * w, rh * h); ctx.fillStyle = '#fff'; ctx.fillText(label, x * w + 4, y * h + 14); };
    zones.forEach((r, i) => one(r, 'zone', 'Zone ' + (i + 1)));
    masks.forEach((r, i) => one(r, 'mask', 'Masque ' + (i + 1)));
    if (drawing) one(drawing.rect, mode, mode === 'zone' ? 'Zone' : 'Masque');
    $('zcount').textContent = zones.length + ' zone(s) surveillée(s) · ' + masks.length + ' masque(s)' + (zones.length ? ' — seules les zones sont analysées' : ' — toute l\'image est analysée (hors masques)');
  }
  const pos = (e) => { const r = cv.getBoundingClientRect(); return [clamp((e.clientX - r.left) / r.width), clamp((e.clientY - r.top) / r.height)]; };
  cv.addEventListener('pointerdown', (e) => { cv.setPointerCapture(e.pointerId); const [x, y] = pos(e); drawing = { x0: x, y0: y, rect: [x, y, 0, 0] }; });
  cv.addEventListener('pointermove', (e) => { if (!drawing) return; const [x, y] = pos(e); drawing.rect = [Math.min(x, drawing.x0), Math.min(y, drawing.y0), Math.abs(x - drawing.x0), Math.abs(y - drawing.y0)]; paint(); });
  const end = (e) => {
    if (!drawing) return; const r = drawing.rect.map((v) => Math.round(v * 1000) / 1000); drawing = null;
    if (e.type !== 'pointercancel' && r[2] >= 0.02 && r[3] >= 0.02) { if (zones.length + masks.length >= 24) $('zmsg').textContent = 'Nombre maximal de rectangles atteint.'; else (mode === 'zone' ? zones : masks).push(r); }
    paint();
  };
  ['pointerup', 'pointercancel'].forEach((t) => cv.addEventListener(t, end));
  const setMode = (m) => { mode = m; $('zmodezone').setAttribute('aria-pressed', m === 'zone' ? 'true' : 'false'); $('zmodemask').setAttribute('aria-pressed', m === 'mask' ? 'true' : 'false'); };
  $('zmodezone').addEventListener('click', () => setMode('zone')); $('zmodemask').addEventListener('click', () => setMode('mask'));
  $('zundo').addEventListener('click', () => { (mode === 'zone' ? zones : masks).pop(); paint(); });
  $('zclear').addEventListener('click', () => { zones = []; masks = []; paint(); });
  $('zclose').addEventListener('click', () => { dlg.hidden = true; img.removeAttribute('src'); });
  window.addEventListener('resize', () => { if (!dlg.hidden) paint(); });

  $('zsave').addEventListener('click', async () => {
    $('zmsg').textContent = 'Enregistrement…';
    const body = { enabled: box.querySelector('.js-det-on').checked, sensitivity: Number(box.querySelector('.js-det-sens').value), pre_s: Number(box.querySelector('.js-det-pre').value), post_s: Number(box.querySelector('.js-det-post').value), zones, masks };
    const r = await fetch('/cameras/' + box.dataset.id + '/detection', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify(body), credentials: 'same-origin' });
    if (r.ok) { box.dataset.zones = JSON.stringify(zones); box.dataset.masks = JSON.stringify(masks); $('zmsg').textContent = 'Enregistré.'; box.querySelector('.js-detmsg').textContent = 'zones enregistrées'; setTimeout(() => { dlg.hidden = true; }, 600); }
    else $('zmsg').textContent = 'Valeurs refusées.';
  });

  document.querySelectorAll('.js-zones').forEach((b) => b.addEventListener('click', () => {
    box = document.querySelector('.js-detbox[data-id="' + b.dataset.id + '"]');
    zones = JSON.parse(box.dataset.zones || '[]'); masks = JSON.parse(box.dataset.masks || '[]');
    $('zname').textContent = b.dataset.name; $('zmsg').textContent = 'Chargement de l\'image…'; setMode('zone'); dlg.hidden = false;
    img.onload = () => { $('zmsg').textContent = ''; paint(); };
    img.onerror = () => { $('zmsg').textContent = 'Image de la caméra indisponible : vous pouvez tout de même dessiner sur un fond neutre.'; paint(); };
    img.src = '/cameras/' + b.dataset.id + '/apercu?ts=' + Date.now();
    paint();
  }));
  window.NvrZones = { get state() { return { zones, masks }; } };
})();
