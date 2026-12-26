'use strict';
/* Utilisateurs : droits par caméra (voir / piloter / exporter), désactivation, retrait des appareils. */
(function () {
  const box = document.getElementById('users');
  if (!box) return;
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const users = JSON.parse(box.dataset.users), cameras = JSON.parse(box.dataset.cameras);
  const fmt = new Intl.DateTimeFormat('fr-FR', { timeZone: box.dataset.tz, dateStyle: 'short', timeStyle: 'short' });
  const ROLE = { admin: 'administrateur', user: 'utilisateur', viewer: 'lecteur' };
  async function post(url, body) {
    const r = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify(body || {}), credentials: 'same-origin' });
    let data = {}; try { data = await r.json(); } catch (e) { /* corps vide */ }
    return { status: r.status, data };
  }
  const el = (tag, props, ...kids) => { const e = Object.assign(document.createElement(tag), props || {}); kids.forEach((k) => e.append(k)); return e; };

  function card(u) {
    const c = el('div', { className: 'card usercard' }); c.dataset.login = u.login;
    const head = el('div', { className: 'row', style: 'align-items:center;gap:.5rem' });
    head.appendChild(el('div', { style: 'flex:1' }, el('b', { textContent: u.login + (u.name && u.name !== u.login ? ' · ' + u.name : '') }),
      el('div', { className: 'muted', textContent: (u.source === 'ldap' ? 'annuaire' : 'local') + ' · ' + (ROLE[u.role] || u.role) + (u.email ? ' · ' + u.email : '') + (u.last ? ' · dernière connexion ' + fmt.format(new Date(u.last.replace(' ', 'T') + 'Z')) : ' · jamais connecté') + (u.disabled ? ' · DÉSACTIVÉ' : '') })));
    const msg = el('span', { className: 'muted', ariaLive: 'polite' });
    if (u.editable) {
      const dis = el('button', { type: 'button', className: 'sec sm js-state', textContent: u.disabled ? 'Réactiver' : 'Désactiver' });
      dis.addEventListener('click', async () => { const r = await post('/utilisateurs/' + u.id + '/etat', { disabled: !u.disabled }); if (r.status === 200) { u.disabled = !u.disabled; render(); } else msg.textContent = 'Refusé.'; });
      const dev = el('button', { type: 'button', className: 'sec sm js-devices', textContent: 'Retirer ses appareils (' + u.devices + ')' });
      dev.addEventListener('click', async () => { const r = await post('/utilisateurs/' + u.id + '/appareils/retirer'); if (r.status === 200) { u.devices = 0; render(); } else msg.textContent = 'Refusé.'; });
      head.append(dis, dev);
    }
    c.appendChild(head);
    if (u.me) { c.appendChild(el('p', { className: 'muted', textContent: 'C\'est votre compte.' })); return c; }
    if (u.role === 'admin') { c.appendChild(el('p', { className: 'muted', textContent: 'Administrateur : voit et pilote toutes les caméras.' + (u.editable ? '' : ' Réservé au super-administrateur.') })); return c; }
    if (!u.editable) { c.appendChild(el('p', { className: 'muted', textContent: u.me ? 'C\'est votre compte.' : 'Réservé au super-administrateur.' })); return c; }
    const det = el('details'); det.appendChild(el('summary', { textContent: 'Droits par caméra (' + u.rights.length + '/' + cameras.length + ')' }));
    if (!cameras.length) det.appendChild(el('p', { className: 'muted', textContent: 'Aucune caméra.' }));
    const table = el('table', { style: 'width:100%;border-collapse:collapse' });
    table.appendChild(el('tr', {}, el('th', { textContent: 'Caméra', style: 'text-align:left' }), el('th', { textContent: 'Voir' }), el('th', { textContent: 'Piloter' }), el('th', { textContent: 'Exporter' })));
    const state = new Map(u.rights.map((r) => [r.camera_id, { ...r }]));
    cameras.forEach((cam) => {
      const r = state.get(cam.id) || { camera_id: cam.id, view: false, ptz: false, export: false };
      const tr = el('tr'); tr.dataset.cam = cam.id; tr.appendChild(el('td', { textContent: cam.name }));
      ['view', 'ptz', 'export'].forEach((k) => {
        const cb = el('input', { type: 'checkbox', checked: r[k], style: 'width:auto' }); cb.dataset.k = k;
        cb.disabled = u.role === 'viewer' && k !== 'view';                      // lecteur : jamais PTZ ni export
        cb.addEventListener('change', () => { r[k] = cb.checked; if (k !== 'view' && cb.checked) { r.view = true; tr.querySelector('[data-k=view]').checked = true; } if (k === 'view' && !cb.checked) { r.ptz = r.export = false; tr.querySelectorAll('[data-k=ptz],[data-k=export]').forEach((x) => { x.checked = false; }); } state.set(cam.id, r); });
        tr.appendChild(el('td', { style: 'text-align:center' }, cb));
      });
      table.appendChild(tr);
    });
    det.appendChild(table);
    const save = el('button', { type: 'button', className: 'sm js-save', textContent: 'Enregistrer les droits' });
    save.addEventListener('click', async () => {
      const rights = cameras.map((cam) => { const r = state.get(cam.id) || { view: false, ptz: false, export: false }; return { camera_id: cam.id, view: !!r.view, ptz: !!r.ptz, export: !!r.export }; });
      const r = await post('/utilisateurs/' + u.id + '/droits', { rights });
      msg.textContent = r.status === 200 ? 'Droits enregistrés.' : 'Refusé.';
      if (r.status === 200) u.rights = rights.filter((x) => x.view || x.ptz || x.export);
    });
    det.append(el('div', { className: 'row', style: 'margin-top:.4rem;align-items:center' }, save, msg));
    c.appendChild(det);
    return c;
  }
  function render() { box.replaceChildren(...users.map(card)); }
  document.getElementById('defaccess').addEventListener('change', async (e) => {
    const r = await post('/utilisateurs/defaut', { default: e.target.value });
    document.getElementById('defmsg').textContent = r.status === 200 ? 'Enregistré.' : 'Refusé.';
  });
  render();
})();
