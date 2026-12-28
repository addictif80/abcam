'use strict';
/* Sauvegarde hors site : saisie de la destination SMB (adresse, compte, mot de passe) → liste des partages → navigation dans les dossiers → essai d'écriture → enregistrement ;
   puis suivi (file d'attente, vérifications, essai de restauration, intégrité). Tout le texte renvoyé par le serveur est inséré avec textContent (jamais en HTML). */
(function () {
  const root = document.getElementById('off'); if (!root) return;
  const csrf = document.querySelector('meta[name="csrf-token"]').content; const tz = root.dataset.tz || 'Europe/Paris';
  const $ = (id) => document.getElementById(id);
  const el = (tag, props, ...kids) => { const e = document.createElement(tag); Object.assign(e, props || {}); kids.forEach((k) => e.append(k)); return e; };
  const post = async (url, body) => {
    const r = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify(body || {}), credentials: 'same-origin' });
    const j = await r.json().catch(() => ({})); return { ok: r.ok && j.ok !== false, status: r.status, j };
  };
  const fmt = (iso) => iso ? new Date(iso.replace(' ', 'T').replace(/Z?$/, 'Z')).toLocaleString('fr-FR', { timeZone: tz, day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—';
  const mo = (n) => (n >= 1073741824 ? (n / 1073741824).toFixed(1) + ' Go' : Math.round((n || 0) / 1048576) + ' Mo');
  const creds = () => ({ host: $('f_host').value.trim(), port: parseInt($('f_port').value, 10) || 445, user: $('f_user').value.trim(), password: $('f_password').value });
  const state = { share: '', path: [] };
  const msg = (t, bad) => { $('f_msg').textContent = t || ''; $('f_msg').style.color = bad ? 'var(--bad)' : ''; };
  const result = (t, bad) => { $('f_result').textContent = t || ''; $('f_result').style.color = bad ? 'var(--bad)' : ''; };
  const err = (r) => (r.j && r.j.message) || (r.status === 429 ? 'Trop d\'essais : patientez une minute.' : r.status === 403 ? 'Reconnectez-vous (connexion récente exigée).' : r.status === 422 ? 'Champs invalides ou mot de passe manquant.' : 'Échec.');

  const destText = () => '\\\\' + $('f_host').value.trim() + '\\' + state.share + (state.path.length ? '\\' + state.path.join('\\') : '');
  const refreshDest = () => { $('f_dest').textContent = state.share ? destText() : '—'; $('f_save').disabled = true; result(''); };

  async function loadFolders() {
    const r = await post('/admin/sauvegarde/dossiers', { ...creds(), share: state.share, path: state.path.join('/') });
    const box = $('f_dirs'); box.replaceChildren();
    const crumbs = $('f_crumbs'); crumbs.replaceChildren();
    const mk = (label, depth) => { const b = el('button', { type: 'button', className: 'sec sm', textContent: label }); b.style.margin = '0 .25rem .25rem 0'; b.addEventListener('click', () => { state.path = state.path.slice(0, depth); refreshDest(); loadFolders(); }); return b; };
    crumbs.append(mk(state.share, 0)); state.path.forEach((p, i) => crumbs.append(mk(p, i + 1)));
    if (!r.ok) { box.append(el('div', { className: 'err', textContent: err(r) })); return; }
    if (!r.j.data.length) box.append(el('div', { className: 'muted', textContent: 'Aucun sous-dossier. Utilisez ce dossier, ou créez-en un.' }));
    r.j.data.forEach((d) => { const b = el('button', { type: 'button', className: 'sec', textContent: '📁 ' + d.name }); b.style.cssText = 'margin:0;text-align:left'; b.addEventListener('click', () => { state.path.push(d.name); refreshDest(); loadFolders(); }); box.append(b); });
  }

  $('off_form').addEventListener('submit', async (e) => {
    e.preventDefault(); msg('Connexion…'); $('f_shares').hidden = true; $('f_browse').hidden = true;
    const r = await post('/admin/sauvegarde/partages', creds());
    if (!r.ok) { msg(err(r), true); return; }
    msg('Connecté : ' + r.j.data.length + ' partage(s).'); $('f_shares').hidden = false;
    const list = $('f_share_list'); list.replaceChildren();
    if (!r.j.data.length) list.append(el('div', { className: 'muted', textContent: 'Ce compte ne voit aucun partage. Créez-en un sur le serveur et donnez-lui accès.' }));
    r.j.data.forEach((s) => {
      const b = el('button', { type: 'button', className: 'sec', textContent: '🗄 ' + s.name + (s.comment ? ' — ' + s.comment : '') }); b.style.cssText = 'margin:0;text-align:left';
      b.addEventListener('click', () => { state.share = s.name; state.path = []; $('f_browse').hidden = false; refreshDest(); loadFolders(); });
      list.append(b);
    });
  });

  $('f_mk').addEventListener('click', async () => {
    const name = $('f_newdir').value.trim(); if (!name) return;
    const r = await post('/admin/sauvegarde/dossiers/creer', { ...creds(), share: state.share, path: [...state.path, name].join('/') });
    if (!r.ok) { result(err(r), true); return; }
    state.path.push(name); $('f_newdir').value = ''; refreshDest(); loadFolders();
  });

  $('f_test').addEventListener('click', async () => {
    result('Essai d\'écriture, de relecture et de suppression…');
    const r = await post('/admin/sauvegarde/essai', { ...creds(), share: state.share, folder: state.path.join('/') });
    if (r.ok) { result('✔ Écriture, relecture et suppression réussies.'); $('f_save').disabled = false; } else result('✘ ' + err(r), true);
  });

  $('f_save').addEventListener('click', async () => {
    result('Enregistrement…');
    const r = await post('/admin/sauvegarde/enregistrer', { ...creds(), share: state.share, folder: state.path.join('/'), kbps: parseInt($('f_kbps').value, 10) || 0 });
    if (!r.ok) { result('✘ ' + err(r), true); return; }
    $('f_password').value = ''; result('✔ Copie hors site activée.');
    if (r.j.new_key) showKey(r.j.new_key, true); else setTimeout(() => location.reload(), 800);
  });

  function showKey(key, first) {
    $('off_keyval').textContent = key; $('off_key').hidden = false; $('off_key').scrollIntoView({ block: 'center' });
    const ok = $('off_keyok'); const hide = $('off_keyhide'); ok.checked = false; hide.disabled = true;
    ok.onchange = () => { hide.disabled = !ok.checked; };
    hide.onclick = () => { $('off_keyval').textContent = ''; $('off_key').hidden = true; if (first) location.reload(); };
    $('off_keycopy').onclick = () => navigator.clipboard && navigator.clipboard.writeText(key).then(() => { $('off_keycopy').textContent = 'Copié'; }).catch(() => {});
  }

  // --- suivi ----------------------------------------------------------------------------------------------------------------------------
  const badge = (ok, t) => el('span', { className: 'badge ' + (ok === true ? 'ok' : ok === false ? 'bad' : 'warn'), textContent: t });
  const kpi = (k, v, d) => { const x = el('div', { className: 'kpi' }, el('div', { className: 'k', textContent: k }), el('div', { className: 'v', textContent: v })); x.querySelector('.v').style.fontSize = '1.15rem'; if (d) x.append(typeof d === 'string' ? el('div', { className: 'd', textContent: d }) : el('div', { className: 'd' }, d)); return x; };
  const actions = [['verify', 'Vérifier la copie maintenant'], ['restore-test', 'Essai de restauration'], ['retry', 'Relancer les envois en échec']];

  function paint(j) {
    const c = j.cfg, s = j.status || {}, ct = s.counts || {};
    const alerts = $('off_alerts'); alerts.replaceChildren();
    if ((j.alerts || []).length) { const ul = el('ul', { style: 'margin:.3rem 0 0 1.1rem;padding:0' }); j.alerts.forEach((a) => ul.append(el('li', { textContent: a }))); alerts.append(el('div', { className: 'card', role: 'alert', style: 'border-color:var(--bad)' }, el('b', { textContent: 'À traiter' }), ul)); }
    const st = $('off_status'); st.replaceChildren();
    if (!c.host || !c.has_key) { $('off_form_title').textContent = 'Choisir la destination'; return; }
    $('off_form_title').textContent = 'Modifier la destination';
    if (!(j.alerts || []).length && c.enabled) alerts.append(el('div', { className: 'card', style: 'border-color:rgba(61,220,151,.4)' }, el('b', { style: 'color:var(--ok)', textContent: 'Tout va bien.' }), el('span', { className: 'muted', textContent: ' Les nouveaux événements sont copiés dès leur création.' })));
    const kp = el('div', { className: 'kpis' });
    kp.append(kpi('Destination', s.destination || (c.user + '@' + c.host + '\\' + c.share), el('span', {}, badge(c.enabled ? (s.blocked ? false : (s.error ? false : true)) : null, !c.enabled ? 'désactivée' : s.blocked ? 'identifiants refusés' : s.error ? 'liaison : ' + s.error + (s.error_detail ? ' (' + s.error_detail + ')' : '') : 'connectée'))));
    kp.append(kpi('Envoyés', String(ct.done || 0), (s.bytes_session ? mo(s.bytes_session) + ' depuis le démarrage' : '')));
    kp.append(kpi('En attente', String(ct.pending || 0), s.current ? 'envoi : ' + s.current.split('/').pop() : (ct.failed ? ct.failed + ' en échec' : '')));
    const v = j.verify || {}; kp.append(kpi('Vérification', fmt(v.at), el('span', {}, badge(v.ok === undefined ? null : v.ok, v.ok === undefined ? 'jamais' : v.ok ? ((v.checked || 0) + ' présents, ' + (v.sample || 0) + ' relus') : 'échec'))));
    const r = j.restore || {}; kp.append(kpi('Essai de restauration', fmt(r.at), el('span', {}, badge(r.ok === undefined ? null : r.ok, r.ok === undefined ? 'jamais' : r.ok ? (r.files || 0) + ' fichiers identiques' : 'échec'))));
    const i = j.integrity || {}; kp.append(kpi('Intégrité locale', fmt(i.at), el('span', {}, badge(i.ok === undefined ? null : i.ok, i.ok === undefined ? 'jamais' : i.ok ? 'intacte' : 'COMPROMISE'))));
    kp.append(kpi('Dernière base envoyée', fmt(s.last_dump_at), ''));
    st.append(kp);
    const card = el('div', { className: 'card' }, el('h2', { style: 'margin-top:0', textContent: 'Actions' }));
    const row = el('div', { className: 'row', style: 'gap:.4rem' });
    actions.forEach(([a, l]) => { const b = el('button', { type: 'button', className: 'sec sm', textContent: l, style: 'margin:0' }); b.addEventListener('click', async () => { $('off_act').textContent = '…'; const x = await post('/admin/sauvegarde/action/' + a, {}); $('off_act').textContent = (x.j && x.j.message) || (x.ok ? 'Lancé.' : 'Refusé.'); setTimeout(load, 4000); }); row.append(b); });
    const kb = el('button', { type: 'button', className: 'sec sm', textContent: 'Afficher la clé de chiffrement', style: 'margin:0' }); kb.addEventListener('click', async () => { const x = await post('/admin/sauvegarde/cle', {}); if (x.ok && x.j.key) showKey(x.j.key, false); else $('off_act').textContent = err(x); }); row.append(kb);
    if (c.enabled) { const d = el('button', { type: 'button', className: 'sec sm', textContent: 'Désactiver', style: 'margin:0' }); d.addEventListener('click', async () => { if (!confirm('Désactiver la copie hors site ? Rien n\'est supprimé à destination ; les nouveaux fichiers ne seront plus envoyés.')) return; await post('/admin/sauvegarde/desactiver', {}); load(); }); row.append(d); }
    card.append(row, el('div', { id: 'off_act', className: 'muted', style: 'margin-top:.5rem', ariaLive: 'polite' }));
    const detail = []; [['Vérification', v.missing, 'absent'], ['Vérification', v.corrupt, 'altéré'], ['Vérification', v.size_mismatch, 'taille différente']].forEach(([l, a, w]) => (a || []).forEach((p) => detail.push(l + ' — ' + w + ' : ' + p)));
    (r.problems || []).forEach((p) => detail.push('Restauration — ' + p)); (i.mismatched || []).forEach((p) => detail.push('Intégrité — modifié : ' + p)); (i.missing || []).forEach((p) => detail.push('Intégrité — disparu : ' + p));
    if (detail.length) { const ul = el('div', { style: 'margin-top:.6rem' }); detail.slice(0, 30).forEach((t) => ul.append(el('div', { className: 'err', textContent: t, style: 'margin:.15rem 0' }))); card.append(ul); }
    if (r.ok && (r.details || []).length) r.details.forEach((t) => card.append(el('div', { className: 'muted', style: 'font-size:.86rem', textContent: '✔ ' + t })));
    card.append(el('p', { className: 'muted', style: 'font-size:.8rem;margin:.6rem 0 0', textContent: 'Vérification de présence chaque jour, relecture d\'un échantillon, essai de restauration chaque mois, contrôle d\'intégrité local chaque jour, base et configuration exportées chaque nuit à 3 h 15.' }));
    st.append(card);
  }

  async function load() { try { const r = await fetch('/admin/sauvegarde/etat', { headers: { Accept: 'application/json' }, credentials: 'same-origin' }); if (r.ok) paint(await r.json()); } catch (e) { /* hors ligne : on réessaie */ } }
  load(); setInterval(() => { if (!document.hidden && $('off_key').hidden) load(); }, 15000);
})();
