'use strict';
/* Personnes (reconnaissance de visages locale) : noms, fusion, séparation d'une image, suppression ; réglages réservés au super-administrateur.
   Tout texte venu du serveur (noms, caméras) est inséré avec textContent. */
(function () {
  const root = document.getElementById('prs'); if (!root) return;
  const csrf = document.querySelector('meta[name="csrf-token"]').content; const isSuper = root.dataset.super === '1'; const tz = root.dataset.tz || 'Europe/Paris';
  const cams = JSON.parse(root.dataset.cameras || '[]');
  const $ = (id) => document.getElementById(id);
  const el = (tag, props, ...kids) => { const e = document.createElement(tag); Object.entries(props || {}).forEach(([k, v]) => { if (k.includes('-')) e.setAttribute(k, v); else e[k] = v; }); kids.forEach((k) => e.append(k)); return e; };
  const call = async (method, url, body) => {
    const r = await fetch(url, { method, headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: body ? JSON.stringify(body) : undefined, credentials: 'same-origin' });
    const j = await r.json().catch(() => ({})); return { ok: r.ok, status: r.status, j };
  };
  const err = (r) => (r.j && (r.j.message || (r.j.errors && Object.values(r.j.errors)[0][0]))) || (r.status === 403 ? 'Reconnectez-vous (connexion récente exigée).' : r.status === 429 ? 'Trop d\'essais : patientez.' : 'Refusé.');
  const fmt = (iso) => iso ? new Date(iso).toLocaleString('fr-FR', { timeZone: tz, day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) : '—';
  let filter = 'all', people = [];

  // ----------------------------------------------------------------------------------------- liste
  async function load() {
    const r = await fetch('/personnes/liste?filter=' + filter, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (!r.ok) return; const j = await r.json(); people = j.persons;
    const e = $('prs_engine'); e.hidden = !!j.engine.engine && j.enabled;
    if (!j.engine.engine) e.textContent = j.engine.unreachable ? 'Le service nvr-core est injoignable.' : 'Le moteur de reconnaissance n\'est pas installé sur ce serveur (modèles absents) : relancez install.sh pour l\'installer.';
    else if (!j.enabled) e.textContent = 'La reconnaissance est désactivée : aucun nouveau visage n\'est enregistré (les personnes existantes restent consultables et sont supprimées selon la conservation).';
    paint();
  }
  function paint() {
    const box = $('prs_list'); box.replaceChildren(); $('prs_empty').hidden = people.length > 0;
    people.forEach((p) => {
      const th = el('div', { className: 'prs-thumbs' });
      p.samples.slice(0, 6).forEach((s, i) => {
        const b = el('button', { type: 'button', title: 'Agrandir' }, el('img', { src: '/personnes/' + p.id + '/vignette/' + s.id, alt: '', loading: 'lazy', className: i === 0 ? 'big' : '' }));
        b.addEventListener('click', () => { window.open('/personnes/' + p.id + '/vignette/' + s.id, '_blank', 'noopener'); });
        if (p.samples.length > 1) { const x = el('span', { className: 'x', textContent: '⤫', title: 'Ce n\'est pas cette personne' }); x.addEventListener('click', async (ev) => { ev.stopPropagation(); if (!confirm('Retirer cette image : elle devient une personne à part ?')) return; const r = await call('POST', '/personnes/echantillons/' + s.id + '/separer'); if (!r.ok) alert(err(r)); load(); }); b.append(x); }
        th.append(b);
      });
      const name = el('input', { value: p.name || '', placeholder: 'Donner un nom', maxLength: 60, style: 'margin:0;flex:1', 'aria-label': 'Nom de la personne' });
      const save = async () => { const r = await call('PUT', '/personnes/' + p.id, { name: name.value.trim() || null }); if (!r.ok) { alert(err(r)); name.value = p.name || ''; return; } load(); };
      name.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); save(); } });
      name.addEventListener('change', save);
      const stat = el('div', { className: 'prs-stat muted' }, el('span', { textContent: p.today + ' aujourd\'hui' }), el('span', { textContent: p.total + ' au total' }), el('span', { textContent: 'vu ' + fmt(p.last_seen) }));
      const where = el('div', { className: 'muted', style: 'font-size:.82rem', textContent: p.cameras.length ? p.cameras.join(', ') : '' });
      const row = el('div', { className: 'row', style: 'gap:.4rem;margin-top:.5rem;flex-wrap:wrap' });
      const btn = (t, f, cls) => { const b = el('button', { type: 'button', className: 'sec sm ' + (cls || ''), textContent: t, style: 'margin:0' }); b.addEventListener('click', f); return b; };
      const others = people.filter((o) => o.id !== p.id && !(p.name && o.name));
      if (others.length) {
        const sel = el('select', { style: 'margin:0;width:auto;max-width:11rem', 'aria-label': 'Fusionner avec' }, el('option', { value: '', textContent: 'C\'est la même personne que…' }));
        others.forEach((o) => sel.append(el('option', { value: o.id, textContent: (o.name || ('Inconnu ' + o.id)) + ' (' + o.total + ')' })));
        sel.addEventListener('change', async () => { if (!sel.value) return; if (!confirm('Fusionner ces deux personnes ? L\'action est définitive.')) { sel.value = ''; return; } const r = await call('POST', '/personnes/' + p.id + '/fusionner', { into: Number(sel.value) }); if (!r.ok) alert(err(r)); load(); });
        row.append(sel);
      }
      if (p.last_event) row.append(el('a', { href: '/lecture?camera=' + p.last_event.camera_id + '&t=' + encodeURIComponent(new Date(new Date(p.last_event.at).getTime() - 5000).toISOString().replace(/\.\d+Z$/, 'Z')), className: 'btn sec sm', textContent: 'Voir la dernière fois', style: 'margin:0' }));
      row.append(btn('Effacer', async () => { if (!confirm('Effacer cette personne ? Ses empreintes, vignettes et passages sont supprimés définitivement.')) return; const r = await call('DELETE', '/personnes/' + p.id); if (!r.ok) alert(err(r)); load(); }, 'danger'));
      box.append(el('div', { className: 'card prs-card' }, th, el('div', { className: 'row', style: 'gap:.4rem;margin:0' }, name), stat, where, row));
    });
  }
  document.querySelectorAll('.js-f').forEach((b) => b.addEventListener('click', () => { filter = b.dataset.f; document.querySelectorAll('.js-f').forEach((x) => x.classList.toggle('active', x === b)); load(); }));

  // ----------------------------------------------------------------------------------------- réglages (super-administrateur)
  if (isSuper) {
    $('s_on').checked = root.dataset.enabled === '1';
    const box = $('s_cams');
    cams.forEach((c) => {
      const on = el('input', { type: 'checkbox', checked: c.faces.enabled && !!c.faces.ack_at, id: 'fc_' + c.id });
      const ack = el('input', { type: 'checkbox', id: 'fa_' + c.id, disabled: !!c.faces.ack_at, checked: !!c.faces.ack_at });
      const note = c.masks === 0 ? ' — aucun masque de confidentialité : vérifiez que la caméra ne filme ni la voie publique ni un voisin.' : '';
      box.append(el('div', { className: 'card', style: 'margin:0;padding:.6rem' },
        el('label', { className: 'row', style: 'gap:.5rem;margin:0' }, on, el('b', { textContent: c.name })),
        el('label', { className: 'row muted', style: 'gap:.5rem;margin:.3rem 0 0;font-size:.85rem' }, ack, document.createTextNode('J\'ai lu l\'avertissement : données biométriques, usage domestique, personnes informées' + note))));
      c.on = on; c.ack = ack;
    });
    $('s_save').addEventListener('click', async () => {
      $('s_msg').textContent = '…';
      const g = await call('POST', '/personnes/reglages', { enabled: $('s_on').checked, unnamed_days: Number($('s_days').value), erase: $('s_erase').checked });
      if (!g.ok) { $('s_msg').textContent = err(g); $('s_msg').style.color = 'var(--bad)'; return; }
      for (const c of cams) {
        const want = c.on.checked, was = c.faces.enabled && !!c.faces.ack_at; if (want === was) continue;
        const r = await call('POST', '/personnes/cameras/' + c.id, { enabled: want, acknowledge: c.ack.checked });
        if (!r.ok) { $('s_msg').textContent = c.name + ' : ' + err(r); $('s_msg').style.color = 'var(--bad)'; return; }
      }
      $('s_msg').style.color = ''; $('s_msg').textContent = '✔ Enregistré.'; $('prs_days').textContent = $('s_days').value; setTimeout(() => location.reload(), 800);
    });
    $('e_confirm').addEventListener('input', () => { $('e_go').disabled = $('e_confirm').value.trim() !== 'EFFACER'; });
    $('e_go').addEventListener('click', async () => { if (!confirm('Effacer TOUTES les personnes enregistrées ?')) return; const r = await call('POST', '/personnes/tout-effacer', { confirm: $('e_confirm').value }); $('e_msg').textContent = r.ok ? '✔ ' + r.j.deleted + ' personne(s) effacée(s).' : err(r); if (r.ok) { $('e_confirm').value = ''; $('e_go').disabled = true; load(); } });
  }
  load(); setInterval(() => { if (!document.hidden && !document.activeElement.matches('input,select')) load(); }, 20000);
})();
