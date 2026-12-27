'use strict';
/* Vue d'ensemble : scène 3D (chargée à la demande), liste de repli, impulsions en temps réel, placement (administrateurs). Texte : textContent uniquement. */
(function () {
  const root = document.getElementById('site'); if (!root) return;
  const $ = (id) => document.getElementById(id);
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const admin = root.dataset.admin === '1';
  const TYPE = { person: ['Personne', '#ff7a59'], vehicle: ['Véhicule', '#6a8dff'], animal: ['Animal', '#3ddc97'], package: ['Colis', '#f5b94e'], motion: ['Mouvement', '#8c97a7'] };
  const rtf = new Intl.RelativeTimeFormat('fr', { numeric: 'auto' });
  let cams = [], scene = null, sel = null, editing = false, lastId = null, saveT = {}, positions = {};
  const h = (tag, props, ...kids) => { const e = document.createElement(tag); if (props) for (const [k, v] of Object.entries(props)) { if (k === 'class') e.className = v; else if (k === 'style') e.style.cssText = v; else if (k === 'dataset') Object.assign(e.dataset, v); else e[k] = v; } kids.flat().forEach((c) => e.append(c)); return e; };
  const ago = (iso) => { const d = (Date.parse(iso) - Date.now()) / 1000, a = Math.abs(d); if (a < 60) return "à l'instant"; if (a < 3600) return rtf.format(Math.round(d / 60), 'minute'); if (a < 86400) return rtf.format(Math.round(d / 3600), 'hour'); return rtf.format(Math.round(d / 86400), 'day'); };
  const post = (url, body) => fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify(body), credentials: 'same-origin' });

  function camCard(c, compact) {
    const t = c.last ? TYPE[c.last.type] || TYPE.motion : null;
    const link = (href, text, cls) => h('a', { class: 'btn sm ' + (cls || 'sec'), href, style: 'margin:0' }, text);
    const box = h('div', { class: compact ? '' : 'card c4', dataset: { cam: c.id } },
      h('div', { style: 'display:flex;align-items:center;gap:.5rem' }, h('b', { style: 'flex:1' }, c.name), h('span', { class: 'badge ' + (c.recording ? 'ok live' : 'warn') }, c.recording ? 'Enregistre' : 'À l\'arrêt')),
      h('div', { class: 'muted', style: 'margin:.35rem 0 .6rem;font-size:.84rem' }, c.last ? h('span', null, h('span', { style: 'color:' + t[1] }, '● '), t[0] + ' ' + ago(c.last.at) + (c.last.description ? ' — ' + c.last.description : '')) : 'Aucune détection sur 24 h', ' · ', c.events_24h + ' sur 24 h'),
      c.ptz ? h('div', { class: 'muted', style: 'font-size:.78rem;margin-bottom:.4rem' }, c.pan0 != null ? '↻ L\'orientation suit le PTZ en direct.' : (admin ? 'Orientation fixe : réglez-la dans « Placer les caméras » pour qu\'elle suive le PTZ.' : 'Orientation fixe.')) : '',
      h('div', { class: 'row', style: 'gap:.4rem' }, link('/?camera=' + c.id, 'Direct', ''), link('/lecture?camera=' + c.id + (c.last ? '&t=' + encodeURIComponent(new Date(Date.parse(c.last.at) - 5000).toISOString()) : ''), 'Relecture', 'sec')));
    return box;
  }
  function renderList() { $('s_list').replaceChildren(...cams.map((c) => camCard(c))); if (!cams.length) $('s_list').append(h('div', { class: 'empty card c12' }, 'Aucune caméra disponible.')); }
  function showCard(id) {
    sel = id; const box = $('s_card'); if (id == null) { box.hidden = true; if (scene) scene.select(null); updateEdit(); return; }
    const c = cams.find((x) => x.id === id); if (!c) return; box.replaceChildren(camCard(c, true)); box.hidden = false; if (scene) scene.select(id); updateEdit();
  }
  function updateEdit() {
    const c = cams.find((x) => x.id === sel); const r = $('s_rot'); if (!r) return;
    r.disabled = !(editing && c); $('s_who').textContent = c ? c.name : ''; if ($('s_ptzrow')) { $('s_ptzrow').hidden = !(editing && c && c.ptz); if (c) { $('s_range').value = c.range || 360; $('s_rev').checked = !!c.rev; } } if (c) { const g = scene && scene.get(c.id); r.value = g ? g.rot : c.rot; $('s_rotv').textContent = r.value + '°'; } else $('s_rotv').textContent = '—';
  }
  async function refresh() {
    const r = await fetch('/vue/donnees', { headers: { Accept: 'application/json' }, credentials: 'same-origin' }).catch(() => null);
    if (!r || !r.ok) { $('s_msg').textContent = 'Chargement impossible.'; return; } $('s_msg').textContent = '';
    cams = (await r.json()).cameras; if (!editing) { renderList(); if (scene) scene.set(cams); if (sel != null) showCard(sel); }
  }
  // Orientation suivie en direct : position PTZ réelle des caméras qui pivotent (lecture seule), 1,5 s d'intervalle, onglet visible seulement.
  async function pollPos() {
    if (document.hidden || !scene) return;
    const r = await fetch('/vue/orientation', { headers: { Accept: 'application/json' }, credentials: 'same-origin' }).catch(() => null); if (!r || !r.ok) return;
    positions = (await r.json()).positions || {}; scene.setPositions(positions);
  }
  async function poll() {
    if (document.hidden) return;
    const r = await fetch('/evenements/recents' + (lastId === null ? '' : '?since_id=' + lastId), { headers: { Accept: 'application/json' }, credentials: 'same-origin' }).catch(() => null); if (!r || !r.ok) return;
    const j = await r.json(); const first = lastId === null; lastId = j.last_id; if (first) return;
    if (j.events.length) { j.events.forEach((e) => { if (scene) scene.pulse(e.camera_id, e.type); }); refresh(); }
  }
  /** Position à enregistrer : x, z, orientation, ET la position PTZ du moment (c'est elle qui relie l'orientation affichée au pan réel). */
  const withPan = (c, p) => { const o = { ...p, range: c.range || 360, rev: !!c.rev }; if (c.ptz && positions[c.id]) o.pan0 = positions[c.id].pan; return o; };
  async function save(id, p) {
    clearTimeout(saveT[id]); saveT[id] = setTimeout(async () => {
      const r = await post('/vue/cameras/' + id, p); $('s_msg').textContent = r.ok ? '' : 'Enregistrement impossible.';
      const c = cams.find((x) => x.id === id); if (c && r.ok) Object.assign(c, p, { placed: true });
    }, 250);
  }
  (async () => {
    await refresh(); renderList();
    try {
      const m = await import('/js/scenes/site.js?v=1');
      scene = m.mountSite($('sitecv'), $('sitescene'), { onSelect: (id) => showCard(id), onMove: (id, p) => { const c = cams.find((x) => x.id === id); if (!c) return; Object.assign(c, p); updateEdit(); save(id, withPan(c, p)); } });
    } catch (e) { scene = null; }
    if (!scene) { $('sitecv').remove(); $('sitefb').hidden = false; } else { scene.set(cams); }
    setInterval(poll, 4000); poll(); setInterval(pollPos, 1500); pollPos(); setInterval(() => { if (!document.hidden && !editing) refresh(); }, 60000);
  })();
  $('v_persp').addEventListener('click', () => { if (scene) scene.topdown(false); $('v_persp').setAttribute('aria-pressed', 'true'); $('v_top').setAttribute('aria-pressed', 'false'); });
  $('v_top').addEventListener('click', () => { if (scene) scene.topdown(true); $('v_top').setAttribute('aria-pressed', 'true'); $('v_persp').setAttribute('aria-pressed', 'false'); });
  const eb = $('v_edit');
  if (eb) {
    eb.addEventListener('click', () => { editing = !editing; eb.textContent = editing ? 'Terminer' : 'Placer les caméras'; $('s_edit').hidden = !editing; if (scene) scene.setEdit(editing); if (editing) { $('v_top').setAttribute('aria-pressed', 'true'); $('v_persp').setAttribute('aria-pressed', 'false'); } else refresh(); updateEdit(); });
    $('s_rot').addEventListener('input', (e) => { const c = cams.find((x) => x.id === sel); if (!c || !scene) return; const d = +e.target.value; scene.rotate(c.id, d); $('s_rotv').textContent = d + '°'; const g = scene.get(c.id); c.rot = d; save(c.id, withPan(c, { x: g.x, z: g.z, rot: d })); });
    const ptzChange = () => { const c = cams.find((x) => x.id === sel); if (!c || !scene) return; c.range = Math.max(90, Math.min(720, Number($('s_range').value) || 360)); c.rev = $('s_rev').checked; const g = scene.get(c.id); save(c.id, withPan(c, { x: g.x, z: g.z, rot: g.rot })); };
    $('s_range').addEventListener('change', ptzChange); $('s_rev').addEventListener('change', ptzChange);
  }
})();
