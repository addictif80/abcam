'use strict';
/* Invitations par e-mail : création (vérifiée dans l'annuaire par le serveur), renvoi, révocation. Tout texte venu du serveur est inséré avec textContent. */
(function () {
  const root = document.getElementById('inv'); if (!root) return;
  const csrf = document.querySelector('meta[name="csrf-token"]').content; const tz = root.dataset.tz || 'Europe/Paris';
  const cams = JSON.parse(root.dataset.cameras || '[]');
  const $ = (id) => document.getElementById(id);
  const el = (tag, props, ...kids) => { const e = document.createElement(tag); Object.assign(e, props || {}); kids.forEach((k) => e.append(k)); return e; };
  const call = async (method, url, body) => {
    const r = await fetch(url, { method, headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: body ? JSON.stringify(body) : undefined, credentials: 'same-origin' });
    const j = await r.json().catch(() => ({})); return { ok: r.ok, status: r.status, j };
  };
  const err = (r) => (r.j && (r.j.message || (r.j.errors && Object.values(r.j.errors)[0][0]))) || (r.status === 429 ? 'Trop d\'essais : patientez.' : r.status === 403 ? 'Refusé.' : 'Échec.');
  const fmt = (iso) => iso ? new Date(iso).toLocaleString('fr-FR', { timeZone: tz, day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) : '—';
  const msg = (t, bad) => { $('i_msg').textContent = t || ''; $('i_msg').style.color = bad ? 'var(--bad)' : ''; };

  const rows = [];
  cams.forEach((c) => {
    const v = el('input', { type: 'checkbox' }), p = el('input', { type: 'checkbox' }), x = el('input', { type: 'checkbox' });
    v.addEventListener('change', () => { if (!v.checked) { p.checked = false; x.checked = false; } }); p.addEventListener('change', () => { if (p.checked) v.checked = true; }); x.addEventListener('change', () => { if (x.checked) v.checked = true; });
    const lab = (inp, t) => el('label', { className: 'row muted', style: 'gap:.3rem;margin:0;font-size:.85rem' }, inp, document.createTextNode(t));
    $('i_cams').append(el('div', { className: 'row', style: 'gap:.8rem;align-items:center;flex-wrap:wrap' }, el('b', { textContent: c.name, style: 'min-width:8rem' }), lab(v, 'voir'), lab(p, 'PTZ'), lab(x, 'export')));
    rows.push({ id: c.id, v, p, x });
  });
  $('i_all').addEventListener('click', () => rows.forEach((r) => { r.v.checked = true; }));
  $('i_none').addEventListener('click', () => rows.forEach((r) => { r.v.checked = r.p.checked = r.x.checked = false; }));

  $('inv_form').addEventListener('submit', async (e) => {
    e.preventDefault(); msg('Vérification dans l\'annuaire…');
    const rights = rows.filter((r) => r.v.checked).map((r) => ({ camera_id: r.id, ptz: r.p.checked, export: r.x.checked }));
    const r = await call('POST', '/invitations', { email: $('i_email').value.trim(), rights });
    if (!r.ok) { msg(err(r), true); return; }
    msg('✔ Invitation envoyée à ' + (r.j.name || r.j.login) + ' (' + r.j.login + ').'); $('i_email').value = ''; load();
  });

  const LABEL = { pending: ['en attente', 'warn'], used: ['acceptée', 'ok'], expired: ['expirée', 'bad'], revoked: ['révoquée', 'bad'] };
  function paint(j) {
    const box = $('inv_list'); box.replaceChildren();
    if (!j.invitations.length) { box.append(el('div', { className: 'muted', textContent: 'Aucune invitation.' })); return; }
    j.invitations.forEach((i) => {
      const [t, c] = LABEL[i.status] || [i.status, 'warn'];
      const head = el('div', { className: 'row', style: 'gap:.5rem;align-items:center;flex-wrap:wrap' }, el('b', { textContent: (i.name || i.login) }), el('span', { className: 'muted', textContent: i.email }), el('span', { className: 'badge ' + c, textContent: t }));
      const meta = el('div', { className: 'muted', style: 'font-size:.82rem', textContent: 'Compte ' + i.login + ' · par ' + (i.by || '?') + ' · envoyée ' + fmt(i.last_sent_at) + (i.sends > 1 ? ' (' + i.sends + ' envois)' : '') + (i.status === 'pending' ? ' · expire ' + fmt(i.expires_at) : '') + (i.used_at ? ' · acceptée ' + fmt(i.used_at) : '') });
      const cam = el('div', { style: 'font-size:.85rem', textContent: i.cameras.length ? 'Caméras : ' + i.cameras.join(', ') : 'Aucune caméra préparée' });
      const row = el('div', { className: 'row', style: 'gap:.4rem;margin-top:.3rem' });
      const b = (t, f, cls) => { const x = el('button', { type: 'button', className: 'sec sm ' + (cls || ''), textContent: t, style: 'margin:0' }); x.addEventListener('click', f); return x; };
      if (i.status === 'pending') {
        row.append(b('Renvoyer', async () => { const r = await call('POST', '/invitations/' + i.id + '/renvoyer'); if (!r.ok) alert(err(r)); load(); }),
          b('Révoquer', async () => { if (!confirm('Révoquer cette invitation ? Le lien cessera de fonctionner.')) return; const r = await call('POST', '/invitations/' + i.id + '/revoquer'); if (!r.ok) alert(err(r)); load(); }, 'danger'));
      }
      box.append(el('div', { className: 'card', style: 'margin:0;padding:.7rem' }, head, meta, cam, row));
    });
  }
  async function load() { try { const r = await fetch('/invitations/liste', { headers: { Accept: 'application/json' }, credentials: 'same-origin' }); if (r.ok) paint(await r.json()); } catch (e) { /* hors ligne */ } }
  if ($('inv_required')) $('inv_required').addEventListener('change', async () => { const r = await call('POST', '/invitations/obligation', { required: $('inv_required').checked }); $('inv_req_msg').textContent = r.ok ? '✔ Enregistré.' : err(r); if (!r.ok) $('inv_required').checked = !$('inv_required').checked; });
  load(); setInterval(() => { if (!document.hidden) load(); }, 30000);
})();
