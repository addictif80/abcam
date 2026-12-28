'use strict';
(function () {
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const $ = (id) => document.getElementById(id);
  const el = (tag, props, ...kids) => { const e = document.createElement(tag); Object.assign(e, props || {}); kids.forEach(k => e.append(k)); return e; };
  async function api(method, url, body) {
    const r = await fetch(url, { method, headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json', 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined, credentials: 'same-origin' });
    let data = null; try { data = await r.json(); } catch (e) { /* image ou vide */ }
    return { status: r.status, data, r };
  }
  let found = [];

  document.querySelectorAll('.js-del').forEach(b => b.addEventListener('click', async () => {
    if (!confirm('Supprimer cette caméra ?')) return;
    const r = await api('POST', '/cameras/' + b.dataset.id + '/supprimer');
    if (r.status === 200) location.reload();
  }));

  // Enregistrement par caméra, conservation, état du stockage
  const recSave = async (id) => {
    const mode = document.querySelector('.js-rec[data-id="' + id + '"]').value, audio = document.querySelector('.js-audio[data-id="' + id + '"]').checked;
    const msg = document.querySelector('.js-recmsg[data-id="' + id + '"]'); msg.textContent = '…';
    if (mode === 'schedule' && JSON.parse(document.querySelector('.js-plan[data-id="' + id + '"]').dataset.windows || '[]').length === 0) { msg.textContent = 'Définissez d\'abord le planning.'; document.querySelector('.js-plan[data-id="' + id + '"]').click(); return; }
    const r = await api('POST', '/cameras/' + id + '/enregistrement', { mode, audio });
    msg.textContent = r.status === 200 ? (r.data.sync ? 'enregistré' : 'enregistré (synchronisation différée)') : (r.data && r.data.message ? r.data.message : 'refusé');
    if (r.status !== 200) document.querySelector('.js-rec[data-id="' + id + '"]').value = document.querySelector('.js-rec[data-id="' + id + '"]').dataset.saved || 'off';
    else document.querySelector('.js-rec[data-id="' + id + '"]').dataset.saved = mode;
  };
  document.querySelectorAll('.js-light').forEach((e) => e.addEventListener('change', async () => {
    const msg = document.querySelector('.js-recmsg[data-id="' + e.dataset.id + '"]'); msg.textContent = '…';
    if (e.checked && !confirm('Activer le pilotage Tapo de la lumière et de la sirène pour cette caméra ?\n\nLe panneau se connectera à la caméra avec le compte caméra. Des identifiants refusés peuvent la faire suspendre quelques dizaines de minutes : lancez d\'abord le diagnostic (docs/LUMIERE.md).')) { e.checked = false; msg.textContent = ''; return; }
    const r = await api('POST', '/light/' + e.dataset.id + '/reglage', { enabled: e.checked });
    msg.textContent = r.status === 200 ? (e.checked ? 'lumière activée' : 'lumière désactivée') : 'refusé'; if (r.status !== 200) e.checked = !e.checked;
  }));
  document.querySelectorAll('.js-rec, .js-audio').forEach((e) => e.addEventListener('change', () => recSave(e.dataset.id)));
  document.querySelectorAll('.js-detbox').forEach((box) => {
    const save = async () => {
      const msg = box.querySelector('.js-detmsg'); msg.textContent = '…';
      const r = await api('POST', '/cameras/' + box.dataset.id + '/detection', {
        enabled: box.querySelector('.js-det-on').checked, sensitivity: Number(box.querySelector('.js-det-sens').value), pre_s: Number(box.querySelector('.js-det-pre').value),
        post_s: Number(box.querySelector('.js-det-post').value), zones: JSON.parse(box.dataset.zones || '[]'), masks: JSON.parse(box.dataset.masks || '[]') });
      msg.textContent = r.status === 200 ? 'enregistré' : 'valeurs refusées';
    };
    box.querySelectorAll('input').forEach((i) => i.addEventListener('change', save));
  });
  if ($('purgebox')) {                                                              // purge totale (super-administrateur) : confirmation à saisir, case distincte pour les verrouillés
    const need = () => ($('purge_locked').checked ? 'PURGER TOUT' : 'PURGER');
    const sync = () => { $('purge_need').textContent = need(); $('purge_go').disabled = $('purge_confirm').value.trim() !== need(); };
    $('purge_locked').addEventListener('change', sync); $('purge_confirm').addEventListener('input', sync); sync();
    const poll = async () => {
      const r = await api('GET', '/stockage/purge-etat'); const s = r.data || {};
      if (s.state === 'running') { $('purge_msg').textContent = 'Purge en cours… ' + (s.segments || 0) + ' enregistrement(s), ' + (s.events || 0) + ' événement(s) supprimés.'; setTimeout(poll, 2000); return; }
      if (s.state === 'done') { $('purge_msg').textContent = '✔ Terminé : ' + s.segments + ' enregistrement(s) et ' + s.events + ' événement(s) supprimés (' + Math.round((s.bytes || 0) / 1048576) + ' Mo)' + (s.failed ? ', ' + s.failed + ' échec(s)' : '') + (s.kept_recent ? ' ; ' + s.kept_recent + ' segment(s) récent(s) épargné(s).' : '.'); $('purge_confirm').value = ''; sync(); }
      else if (s.state === 'skipped') $('purge_msg').textContent = 'Volume vidéo absent : rien n\'a été supprimé.';
      else if (s.state === 'error') $('purge_msg').textContent = 'La purge a échoué : voir les journaux de nvr-core.';
    };
    $('purge_go').addEventListener('click', async () => {
      if (!confirm('Supprimer définitivement ' + ($('purge_locked').checked ? 'TOUS les enregistrements, y compris les éléments verrouillés' : 'tous les enregistrements non verrouillés') + ' de cette machine ?')) return;
      $('purge_go').disabled = true; $('purge_msg').textContent = '…';
      const r = await api('POST', '/stockage/purger', { include_locked: $('purge_locked').checked, confirm: $('purge_confirm').value });
      if (r.status === 200) poll(); else { $('purge_msg').textContent = (r.data && r.data.message) || (r.status === 403 ? 'Reconnectez-vous (connexion récente exigée).' : r.status === 429 ? 'Trop d\'essais : patientez.' : 'Refusé.'); sync(); }
    });
    poll();
  }
  if ($('retsave')) $('retsave').addEventListener('click', async () => { const r = await api('POST', '/stockage/retention', { retention_days: Number($('ret').value) }); $('recstate').textContent = r.status === 200 ? 'Conservation enregistrée.' : 'Valeur refusée (1 à 365 jours).'; });
  if ($('recstate')) api('GET', '/stockage/etat').then((r) => {
    if (r.status !== 200) { $('recstate').textContent = 'État du stockage indisponible.'; return; }
    const cams = Object.entries(r.data.cameras || {}).map(([id, c]) => 'caméra ' + id + ' : ' + c.state).join(' · ');
    $('recstate').textContent = (r.data.volume ? 'Volume vidéo prêt' : 'VOLUME VIDÉO ABSENT (aucune écriture)') + (r.data.disk_full ? ' · DISQUE PLEIN' : '') + (cams ? ' · ' + cams : '');
  });

  const scan = $('scan');
  if (!scan) return;
  scan.addEventListener('click', async () => {
    scan.disabled = true; $('prog').hidden = false; $('prog').value = 0; $('scanmsg').textContent = 'Recherche en cours…'; $('found').hidden = true;
    const s = await api('POST', '/cameras/scan');
    if (s.status !== 202) { $('scanmsg').textContent = (s.data && s.data.error) || 'Recherche impossible.'; scan.disabled = false; return; }
    const id = s.data.job_id;
    for (;;) {
      await new Promise(r => setTimeout(r, 1000));
      const g = await api('GET', '/cameras/scan/' + id);
      if (g.status !== 200) { $('scanmsg').textContent = 'Recherche interrompue.'; break; }
      $('prog').value = g.data.progress;
      if (g.data.state === 'done') { found = g.data.results; render(); $('scanmsg').textContent = found.length + ' appareil(s) trouvé(s).'; break; }
      if (g.data.state === 'failed') { $('scanmsg').textContent = 'La recherche a échoué.'; break; }
    }
    $('prog').hidden = true; scan.disabled = false;
  });

  function badge(text, cls) { return el('span', { className: 'badge ' + (cls || ''), textContent: text }); }

  function render() {
    const list = $('list'); list.replaceChildren();
    found.forEach((f, i) => {
      const chk = el('input', { type: 'checkbox', id: 'c' + i, disabled: f.already, style: 'width:auto;flex:0' });
      const name = el('input', { id: 'n' + i, value: f.hint_model ? 'Caméra ' + f.hint_model : 'Caméra ' + f.ip.split('.').pop(), maxLength: 80 });
      const head = el('div', { className: 'row' }, chk,
        el('div', { style: 'flex:3' }, el('strong', { textContent: f.ip }), el('br'),
          el('span', { className: 'muted', textContent: [f.mac || 'MAC inconnue', f.hint_model || null].filter(Boolean).join(' · ') })));
      const state = el('div', { id: 's' + i });
      if (f.already) state.append(badge('déjà ajoutée', 'ok'));
      if (f.ip_changed) {
        const b = el('button', { className: 'sec sm', textContent: "Mettre à jour l'adresse" });
        b.addEventListener('click', async () => { const r = await api('POST', '/cameras/' + f.camera_id + '/ip', { ip: f.ip }); if (r.status === 200) location.reload(); });
        state.append(badge('adresse modifiée', 'warn'), ' ', b);
      }
      if (!f.rtsp && !f.onvif) state.append(badge('ni RTSP ni ONVIF', 'warn'));
      const card = el('div', { className: 'card' }, head);
      if (!f.already) card.append(name);
      card.append(state, el('div', { id: 'p' + i }));
      list.append(card);
    });
    $('found').hidden = false;
  }

  const creds = () => ({ username: $('cu').value.trim(), password: $('cp').value });
  const checked = () => found.map((f, i) => ({ f, i })).filter(x => $('c' + x.i) && $('c' + x.i).checked);

  $('detect').addEventListener('click', async () => {
    const c = creds(); if (!c.username || !c.password) { alert('Saisissez les identifiants communs.'); return; }
    for (const { f, i } of checked()) {
      const st = $('s' + i); st.replaceChildren(badge('analyse…'));
      const r = await api('POST', '/cameras/probe', { ip: f.ip, ...c });
      st.replaceChildren();
      if (r.status !== 200) { st.append(badge('erreur', 'bad')); continue; }
      const d = r.data;
      if (d.auth_failed && !d.ok) st.append(badge('identifiants refusés', 'bad'));
      else if (!d.ok) st.append(badge('aucun flux détecté', 'bad'));
      else {
        st.append(badge('principal : ' + (d.main.ok ? (d.main.video || 'ok') : 'absent'), d.main.ok ? 'ok' : 'warn'), ' ',
                  badge('secondaire : ' + (d.sub.ok ? (d.sub.video || 'ok') : 'absent'), d.sub.ok ? 'ok' : 'warn'));
        if (d.device && d.device.model) { f.hint_model = d.device.model; st.append(' ', badge(d.device.model)); }
        const b = el('button', { className: 'sec sm', textContent: 'Aperçu' });
        b.addEventListener('click', () => preview(f, i, d.sub.ok ? 'stream2' : 'stream1'));
        st.append(' ', b);
      }
    }
  });

  async function preview(f, i, path) {
    const box = $('p' + i); box.replaceChildren(el('span', { className: 'muted', textContent: 'Chargement de l\'aperçu…' }));
    const r = await fetch('/cameras/snapshot', { method: 'POST', headers: { 'X-CSRF-TOKEN': csrf, 'Content-Type': 'application/json' }, body: JSON.stringify({ ip: f.ip, path, ...creds() }), credentials: 'same-origin' });
    if (!r.ok) { box.replaceChildren(badge('aperçu indisponible', 'warn')); return; }
    const url = URL.createObjectURL(await r.blob());
    box.replaceChildren(el('img', { className: 'snap', src: url, alt: 'Aperçu de ' + f.ip, onload: () => setTimeout(() => URL.revokeObjectURL(url), 5000) }));
  }

  $('addsel').addEventListener('click', async () => {
    const c = creds(); const sel = checked();
    if (!sel.length) { alert('Cochez au moins une caméra.'); return; }
    if (!c.username || !c.password) { alert('Saisissez les identifiants communs.'); return; }
    const items = sel.map(({ f, i }) => ({ name: $('n' + i).value.trim() || ('Caméra ' + f.ip), ip: f.ip, mac: f.mac || null, model: f.hint_model || null, ...c }));
    const r = await api('POST', '/cameras', { items });
    if (r.status !== 200) { alert('Ajout impossible.'); return; }
    const bad = r.data.results.filter(x => !x.ok);
    if (bad.length) alert(bad.map(b => b.ip + ' : ' + b.error).join('\n')); else location.reload();
  });

  $('madd').addEventListener('click', async () => {
    const r = await api('POST', '/cameras', { items: [{ name: $('mn').value.trim(), ip: $('mi').value.trim(), username: $('mu').value.trim(), password: $('mp').value }] });
    const x = r.data && r.data.results && r.data.results[0];
    if (x && x.ok) location.reload(); else $('mmsg').textContent = (x && x.error) || (r.data && r.data.message) || 'Ajout impossible.';
  });
})();
