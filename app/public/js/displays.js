'use strict';
/* Écrans d'affichage : associer par code, modifier, réassocier, révoquer. Tout texte venu du serveur est inséré avec textContent. */
(function () {
  const root = document.getElementById('dsp'); if (!root) return;
  const csrf = document.querySelector('meta[name="csrf-token"]').content; const cams = JSON.parse(root.dataset.cameras || '[]');
  const $ = (id) => document.getElementById(id);
  const el = (tag, props, ...kids) => { const e = document.createElement(tag); Object.assign(e, props || {}); kids.forEach((k) => e.append(k)); return e; };
  const call = async (method, url, body) => {
    const r = await fetch(url, { method, headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: body ? JSON.stringify(body) : undefined, credentials: 'same-origin' });
    const j = await r.json().catch(() => ({})); return { ok: r.ok, status: r.status, j };
  };
  let editing = null, list = [];
  $('dsp_url').textContent = location.origin + '/ecran';
  cams.forEach((c) => { const cb = el('input', { type: 'checkbox', value: c.id }); $('d_cams').append(el('label', { className: 'row', style: 'gap:.5rem;margin:0' }, cb, document.createTextNode(c.name))); });
  const checked = () => [...$('d_cams').querySelectorAll('input:checked')].map((c) => Number(c.value));
  const msg = (t, bad) => { $('d_msg').textContent = t || ''; $('d_msg').style.color = bad ? 'var(--bad)' : ''; };
  const err = (r) => (r.j && (r.j.message || (r.j.errors && Object.values(r.j.errors)[0][0]))) || (r.status === 403 ? 'Reconnectez-vous (connexion récente exigée).' : r.status === 429 ? 'Trop d\'essais : patientez une minute.' : 'Échec.');
  const ago = (iso) => { if (!iso) return 'jamais'; const s = Math.max(0, (Date.now() - new Date(iso.replace(' ', 'T').replace(/Z?$/, 'Z')).getTime()) / 1000); return s < 90 ? 'à l\'instant' : s < 5400 ? Math.round(s / 60) + ' min' : s < 172800 ? Math.round(s / 3600) + ' h' : Math.round(s / 86400) + ' j'; };

  function fill(d) {
    editing = d ? d.id : null;
    $('d_name').value = d ? d.name : ''; $('d_size').value = d ? String(d.config.size) : 'auto'; $('d_rotate').value = d ? String(d.config.rotate_s) : '0';
    $('d_main').checked = d ? d.config.allow_main : false; $('d_clock').checked = d ? d.config.clock : true; $('d_names').checked = d ? d.config.names : true; $('d_nets').value = d ? d.networks : '';
    $('d_cams').querySelectorAll('input').forEach((cb) => { cb.checked = d ? d.camera_ids.includes(Number(cb.value)) : false; });
    $('dsp_code_row').hidden = !!d; $('dsp_replace_row').hidden = !!d; $('d_cancel').hidden = !d; $('d_save').textContent = d ? 'Enregistrer les modifications' : 'Associer'; $('dsp_title').textContent = d ? 'Modifier « ' + d.name + ' »' : 'Associer un écran';
    $('d_code').required = !d; msg('');
    if (d) $('dsp_form').scrollIntoView({ block: 'center' });
  }
  $('d_cancel').addEventListener('click', () => fill(null));
  $('d_code').addEventListener('input', () => { const v = $('d_code').value.replace(/[^A-Za-z0-9]/g, '').toUpperCase().slice(0, 8); $('d_code').value = v.length > 4 ? v.slice(0, 4) + '-' + v.slice(4) : v; });

  $('dsp_form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = { name: $('d_name').value.trim(), camera_ids: checked(), size: $('d_size').value === 'auto' ? 'auto' : Number($('d_size').value), rotate_s: Number($('d_rotate').value), allow_main: $('d_main').checked, clock: $('d_clock').checked, names: $('d_names').checked, networks: $('d_nets').value.trim() };
    if (!body.camera_ids.length) { msg('Choisissez au moins une caméra.', true); return; }
    msg('…');
    const r = editing ? await call('PUT', '/admin/ecrans/' + editing, body) : await call('POST', '/admin/ecrans/associer', { ...body, code: $('d_code').value, replace_id: $('d_replace').value ? Number($('d_replace').value) : null });
    if (!r.ok) { msg(err(r), true); return; }
    const was = editing; fill(null); $('d_code').value = ''; msg(was ? '✔ Modifications enregistrées (l\'écran les applique en moins d\'une minute).' : '✔ Écran associé : il démarre dans quelques secondes.'); load();
  });

  const paint = () => {
    const box = $('dsp_list'); box.replaceChildren();
    const rep = $('d_replace'); const cur = rep.value; rep.replaceChildren(el('option', { value: '', textContent: '— nouvel écran —' })); list.forEach((d) => rep.append(el('option', { value: d.id, textContent: d.name }))); rep.value = cur;
    if (!list.length) { box.append(el('div', { className: 'muted', textContent: 'Aucun écran associé.' })); return; }
    list.forEach((d) => {
      const names = d.camera_ids.map((id) => (cams.find((c) => c.id === id) || { name: '#' + id }).name).join(', ');
      const status = el('span', { className: 'badge ' + (d.revoked ? 'bad' : d.online ? 'ok' : 'warn'), textContent: d.revoked ? 'révoqué' : d.online ? 'en ligne' : 'hors ligne' });
      const head = el('div', { className: 'row', style: 'gap:.5rem;align-items:center;flex-wrap:wrap' }, el('b', { textContent: d.name }), status);
      const meta = el('div', { className: 'muted', style: 'font-size:.85rem', textContent: names + ' — ' + (d.config.size === 'auto' ? 'cases automatiques' : d.config.size + ' case(s)') + (d.config.rotate_s ? ', rotation ' + d.config.rotate_s + ' s' : '') + (d.config.allow_main ? ', flux principal autorisé' : '') });
      const seen = el('div', { className: 'muted', style: 'font-size:.82rem', textContent: 'Vu ' + ago(d.last_seen_at) + (d.last_ip ? ' · ' + d.last_ip : '') + (d.last_ua ? ' · ' + d.last_ua.slice(0, 70) : '') + (d.networks ? ' · réseaux : ' + d.networks : '') });
      const row = el('div', { className: 'row', style: 'gap:.4rem;margin-top:.3rem' });
      const b = (t, f) => { const x = el('button', { type: 'button', className: 'sec sm', textContent: t, style: 'margin:0' }); x.addEventListener('click', f); return x; };
      if (!d.revoked) row.append(b('Modifier', () => fill(d)), b('Réassocier (nouveau code)', () => { fill(null); $('d_replace').value = String(d.id); $('d_name').value = d.name; $('d_cams').querySelectorAll('input').forEach((cb) => { cb.checked = d.camera_ids.includes(Number(cb.value)); }); $('d_size').value = String(d.config.size); $('d_rotate').value = String(d.config.rotate_s); $('d_main').checked = d.config.allow_main; $('d_clock').checked = d.config.clock; $('d_names').checked = d.config.names; $('d_nets').value = d.networks; $('d_code').focus(); msg('Saisissez le code affiché sur l\'écran à relier : l\'ancien jeton cessera de fonctionner.'); }),
        b('Révoquer', async () => { if (!confirm('Révoquer « ' + d.name + ' » ? Il ne pourra plus rien afficher (flux ouverts coupés à la prochaine reconnexion, au plus tard en une heure).')) return; await call('POST', '/admin/ecrans/' + d.id + '/revoquer'); load(); }));
      row.append(b('Supprimer', async () => { if (!confirm('Supprimer « ' + d.name + ' » ? Son accès est révoqué.')) return; await call('DELETE', '/admin/ecrans/' + d.id); load(); }));
      box.append(el('div', { className: 'card', style: 'margin:0;padding:.7rem' }, head, meta, seen, row));
    });
  };
  async function load() { try { const r = await fetch('/admin/ecrans/etat', { headers: { Accept: 'application/json' }, credentials: 'same-origin' }); if (r.ok) { list = (await r.json()).displays; paint(); } } catch (e) { /* hors ligne */ } }
  fill(null); load(); setInterval(() => { if (!document.hidden) load(); }, 20000);
})();
