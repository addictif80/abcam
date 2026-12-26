'use strict';
/* Écran Modes : bascule Maison / Absent / Automatique, planning « Absent », profil de chaque caméra par mode. */
(function () {
  const root = document.getElementById('modes');
  if (!root) return;
  const $ = (id) => document.getElementById(id);
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const cameras = JSON.parse(root.dataset.cameras);
  let windows = JSON.parse(root.dataset.windows), state = JSON.parse(root.dataset.state);
  const DAYS = ['L', 'M', 'M', 'J', 'V', 'S', 'D'], DAYN = ['lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi', 'dimanche'];
  async function post(url, body) {
    const r = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify(body || {}), credentials: 'same-origin' });
    let data = {}; try { data = await r.json(); } catch (e) { /* corps vide */ }
    return { status: r.status, data };
  }
  const el = (tag, props, ...kids) => { const e = Object.assign(document.createElement(tag), props || {}); kids.forEach((k) => e.append(k)); return e; };

  function paintMode() {
    $('m_home').setAttribute('aria-pressed', !state.auto && state.mode === 'home' ? 'true' : 'false');
    $('m_away').setAttribute('aria-pressed', !state.auto && state.mode === 'away' ? 'true' : 'false');
    $('m_auto').setAttribute('aria-pressed', state.auto ? 'true' : 'false');
    $('m_status').textContent = 'Mode appliqué : ' + (state.mode === 'away' ? 'Absent' : 'Maison') + (state.auto ? ' (selon le planning)' : ' (choix manuel)') + (state.has_schedule ? '' : ' · aucun planning défini');
  }
  async function setMode(m) {
    const r = await post('/mode', { mode: m });
    if (r.status === 200) { state = r.data; paintMode(); } else $('m_status').textContent = r.data.message || 'Refusé.';
  }
  $('m_home').addEventListener('click', () => setMode('home')); $('m_away').addEventListener('click', () => setMode('away')); $('m_auto').addEventListener('click', () => setMode('auto'));

  function row(w, i) {
    const r = el('div', { className: 'row planrow', style: 'gap:.3rem;align-items:center;margin:.3rem 0;padding:.3rem;border:1px solid var(--line);border-radius:.4rem' });
    const days = el('span', { style: 'display:flex;gap:.15rem' });
    DAYS.forEach((d, k) => {
      const b = el('button', { type: 'button', className: 'chip', textContent: d, title: DAYN[k], style: 'padding:.2rem .5rem;min-width:2rem' }); b.dataset.day = k + 1; b.setAttribute('aria-pressed', w.days.includes(k + 1) ? 'true' : 'false');
      b.addEventListener('click', () => { const on = b.getAttribute('aria-pressed') !== 'true'; b.setAttribute('aria-pressed', on ? 'true' : 'false'); w.days = on ? [...w.days, k + 1].sort() : w.days.filter((x) => x !== k + 1); });
      days.appendChild(b);
    });
    const from = el('input', { type: 'time', className: 'plfrom', value: w.from, style: 'width:auto;padding:.3rem' }); from.addEventListener('change', () => { w.from = from.value; });
    const to = el('input', { type: 'time', className: 'plto', value: w.to === '24:00' ? '00:00' : w.to, style: 'width:auto;padding:.3rem' }); to.addEventListener('change', () => { w.to = to.value === '00:00' ? '24:00' : to.value; });
    const del = el('button', { type: 'button', className: 'sec sm', textContent: '✕', ariaLabel: 'Supprimer cette plage' }); del.addEventListener('click', () => { windows.splice(i, 1); paintRows(); });
    r.append(days, from, document.createTextNode('→'), to, del); return r;
  }
  const paintRows = () => { $('p_rows').replaceChildren(...windows.map(row)); if (!windows.length) $('p_rows').appendChild(el('p', { className: 'muted', textContent: 'Aucune plage : le mode automatique reste « Maison ».' })); };
  $('p_add').addEventListener('click', () => { windows.push({ days: [1, 2, 3, 4, 5], from: '08:00', to: '18:00' }); paintRows(); });
  $('p_work').addEventListener('click', () => { windows = [{ days: [1, 2, 3, 4, 5], from: '08:00', to: '18:00' }]; paintRows(); });
  $('p_save').addEventListener('click', async () => {
    for (const w of windows) { if (!w.days.length || !w.from || !w.to || w.from === (w.to === '24:00' ? '00:00' : w.to)) { $('p_msg').textContent = 'Chaque plage : au moins un jour, début et fin différents.'; return; } }
    const r = await post('/modes/planning', { windows });
    if (r.status === 200) { state = r.data; paintMode(); $('p_msg').textContent = 'Planning enregistré.'; } else $('p_msg').textContent = r.data.message || 'Planning refusé.';
  });

  const FIELDS = [['record', 'Enregistrement', [['', 'Comme d\'habitude'], ['off', 'Arrêté'], ['continuous', 'Continu'], ['event', 'Sur événement']]],
    ['detect', 'Détection de mouvement', [['', 'Comme d\'habitude'], ['true', 'Activée'], ['false', 'Coupée']]], ['patrol', 'Patrouille', [['', 'Comme d\'habitude'], ['true', 'Active'], ['false', 'Coupée']]],
    ['notify', 'Notifications', [['', 'Comme d\'habitude'], ['true', 'Envoyées'], ['false', 'Coupées']]]];
  const val = (v) => (v === null || v === undefined ? '' : String(v));
  function camCard(c) {
    const card = el('div', { className: 'card camcard' }); card.dataset.cam = c.id;
    card.appendChild(el('strong', { textContent: c.name }));
    const t = el('table', { style: 'width:100%;border-collapse:collapse;margin-top:.4rem' });
    t.appendChild(el('tr', {}, el('th', { style: 'text-align:left', textContent: '' }), el('th', { textContent: '🏠 Maison' }), el('th', { textContent: '🚪 Absent' })));
    FIELDS.forEach(([k, label, opts]) => {
      const tr = el('tr', {}, el('td', { textContent: label }));
      ['home', 'away'].forEach((m) => {
        const s = el('select', { style: 'width:100%' }); s.dataset.mode = m; s.dataset.key = k;
        opts.forEach(([v, text]) => s.appendChild(el('option', { value: v, textContent: text, selected: val(c[m][k]) === v })));
        tr.appendChild(el('td', {}, s));
      });
      t.appendChild(tr);
    });
    const msg = el('span', { className: 'muted', ariaLive: 'polite' });
    const save = el('button', { type: 'button', className: 'sm js-save', textContent: 'Enregistrer' });
    save.addEventListener('click', async () => {
      const body = { home: {}, away: {} };
      card.querySelectorAll('select').forEach((s) => { const v = s.value; body[s.dataset.mode][s.dataset.key] = v === '' ? null : (s.dataset.key === 'record' ? v : v === 'true'); });
      const r = await post('/modes/cameras/' + c.id, body);
      msg.textContent = r.status === 200 ? 'Enregistré.' : (r.data.message || 'Refusé.');
    });
    card.append(t, el('div', { className: 'row', style: 'margin-top:.4rem;align-items:center' }, save, msg));
    return card;
  }
  $('m_cams').replaceChildren(...cameras.map(camCard));
  if (!cameras.length) $('m_cams').appendChild(el('p', { className: 'muted', textContent: 'Aucune caméra.' }));
  paintMode(); paintRows();
})();
