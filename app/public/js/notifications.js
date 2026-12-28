'use strict';
/* Page Notifications : activation sur l'appareil (Web Push), appareils, préférences, pause. */
(function () {
  const root = document.getElementById('np');
  if (!root) return;
  const $ = (id) => document.getElementById(id);
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const cameras = JSON.parse(root.dataset.cameras), types = JSON.parse(root.dataset.types), prefs = JSON.parse(root.dataset.prefs);
  let devices = JSON.parse(root.dataset.devices);
  const fmt = new Intl.DateTimeFormat('fr-FR', { timeZone: root.dataset.tz, dateStyle: 'short', timeStyle: 'short' });
  const post = (url, body) => fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify(body || {}), credentials: 'same-origin' });
  const pwa = () => window.NvrPwa;

  // ---- cet appareil ----------------------------------------------------------------------------------------------------------------
  async function refreshDevice() {
    const p = pwa(); const st = $('n_status');
    ['n_install', 'n_enable', 'n_disable', 'n_test'].forEach((id) => { $(id).hidden = true; });
    $('n_ios').hidden = !(p.ios && !p.standalone);
    if (!window.isSecureContext) { st.textContent = 'Les notifications exigent une connexion sécurisée (HTTPS).'; return; }
    if (p.ios && !p.standalone) { st.textContent = 'Notifications indisponibles tant que l\'application n\'est pas ajoutée à l\'écran d\'accueil.'; return; }
    if (!(await p.pushSupported())) { st.textContent = 'Ce navigateur ne gère pas les notifications push.'; return; }
    if (p.canInstall && !p.standalone) $('n_install').hidden = false;
    if (Notification.permission === 'denied') { st.textContent = 'Les notifications sont bloquées pour ce site dans les réglages du navigateur : autorisez-les, puis rechargez.'; return; }
    const sub = await p.subscription();
    if (sub && Notification.permission === 'granted') { st.textContent = '✔ Notifications activées sur cet appareil.'; $('n_disable').hidden = false; $('n_test').hidden = false; }
    else { st.textContent = 'Notifications non activées sur cet appareil.'; $('n_enable').hidden = false; }
  }
  document.addEventListener('nvr:installable', refreshDevice); document.addEventListener('nvr:installed', refreshDevice);
  $('n_install').addEventListener('click', async () => { await pwa().install(); refreshDevice(); });
  $('n_enable').addEventListener('click', async () => {
    $('n_msg').textContent = 'Activation…';
    try { await pwa().subscribe(); $('n_msg').textContent = 'Notifications activées.'; location.reload(); }
    catch (e) { $('n_msg').textContent = e.message === 'denied' ? 'Autorisation refusée.' : e.message === 'server' ? 'Le serveur a refusé cet appareil.' : 'Activation impossible.'; }
  });
  $('n_disable').addEventListener('click', async () => { await pwa().unsubscribe(); $('n_msg').textContent = 'Notifications désactivées sur cet appareil.'; location.reload(); });
  $('n_test').addEventListener('click', async () => { const r = await post('/push/test'); $('n_msg').textContent = r.ok ? 'Test envoyé : la notification arrive dans quelques secondes.' : 'Envoi impossible.'; });

  // ---- appareils -------------------------------------------------------------------------------------------------------------------
  function paintDevices() {
    const box = $('n_devices'); box.replaceChildren();
    if (!devices.length) { const p = document.createElement('p'); p.className = 'muted'; p.textContent = 'Aucun appareil abonné.'; box.appendChild(p); return; }
    devices.forEach((d) => {
      const row = document.createElement('div'); row.className = 'card ndevice'; row.dataset.id = d.id; row.style.cssText = 'display:flex;gap:.6rem;align-items:center;flex-wrap:wrap';
      const t = document.createElement('div'); t.style.flex = '1';
      const b = document.createElement('b'); b.textContent = d.label;
      const m = document.createElement('div'); m.className = 'muted'; m.textContent = 'Ajouté le ' + fmt.format(new Date(d.created.replace(' ', 'T') + 'Z')) + (d.last ? ' · dernière livraison ' + fmt.format(new Date(d.last.replace(' ', 'T') + 'Z')) : ' · aucune livraison encore') + (d.failing ? ' · ÉCHECS RÉPÉTÉS' : '');
      t.append(b, m);
      const x = document.createElement('button'); x.type = 'button'; x.className = 'sec sm js-rm'; x.textContent = 'Retirer';
      x.addEventListener('click', async () => { const r = await post('/push/appareils/' + d.id + '/retirer'); if (r.ok) { devices = devices.filter((e) => e.id !== d.id); paintDevices(); } });
      row.append(t, x); box.appendChild(row);
    });
  }

  // ---- préférences -----------------------------------------------------------------------------------------------------------------
  function paintRules() {
    const t = document.createElement('table'); t.style.cssText = 'width:100%;border-collapse:collapse';
    const head = document.createElement('tr'); head.appendChild(document.createElement('th')).textContent = '';
    Object.values(types).forEach((l) => { const th = document.createElement('th'); th.textContent = l; th.style.fontWeight = '600'; head.appendChild(th); }); t.appendChild(head);
    cameras.forEach((c) => {
      const tr = document.createElement('tr'); tr.dataset.cam = c.id; const td = document.createElement('td'); td.textContent = c.name; tr.appendChild(td);
      const on = Array.isArray(prefs.rules[c.id]) ? prefs.rules[c.id] : Object.keys(types);
      Object.keys(types).forEach((k) => { const cell = document.createElement('td'); cell.style.textAlign = 'center'; const cb = document.createElement('input'); cb.type = 'checkbox'; cb.style.width = 'auto'; cb.dataset.type = k; cb.checked = on.includes(k); cell.appendChild(cb); tr.appendChild(cell); });
      t.appendChild(tr);
    });
    $('n_rules').replaceChildren(t);
    if (!cameras.length) { const p = document.createElement('p'); p.className = 'muted'; p.textContent = 'Aucune caméra autorisée pour votre compte.'; $('n_rules').replaceChildren(p); }
  }
  function paintPrefs() {
    $('n_on').checked = prefs.enabled; $('n_img').checked = prefs.with_image; $('n_hide').checked = !!prefs.hide_names; $('n_qs').value = prefs.quiet_start || ''; $('n_qe').value = prefs.quiet_end || '';
    $('n_pause').textContent = prefs.paused_until && prefs.paused_until > new Date().toISOString().slice(0, 19).replace('T', ' ') ? 'En pause jusqu\'à ' + fmt.format(new Date(prefs.paused_until.replace(' ', 'T') + 'Z')) : '';
  }
  $('n_qclear').addEventListener('click', () => { $('n_qs').value = ''; $('n_qe').value = ''; });
  document.querySelectorAll('.n-pause').forEach((b) => b.addEventListener('click', async () => {
    const r = await post('/notifications/pause', { for: b.dataset.for }); const j = await r.json().catch(() => ({}));
    prefs.paused_until = j.until ? j.until.replace('T', ' ').replace('Z', '') : null; paintPrefs();
  }));
  $('n_save').addEventListener('click', async () => {
    const rules = {}; document.querySelectorAll('#n_rules tr[data-cam]').forEach((tr) => { rules[tr.dataset.cam] = [...tr.querySelectorAll('input:checked')].map((i) => i.dataset.type); });
    const body = { enabled: $('n_on').checked, with_image: $('n_img').checked, hide_names: $('n_hide').checked, quiet_start: $('n_qs').value || null, quiet_end: $('n_qe').value || null, rules };
    const r = await post('/notifications/reglages', body); const j = await r.json().catch(() => ({}));
    $('n_smsg').textContent = r.ok ? 'Préférences enregistrées.' : (j.message || 'Refusé.');
    if (r.ok) Object.assign(prefs, { enabled: body.enabled, with_image: body.with_image, hide_names: body.hide_names, quiet_start: body.quiet_start, quiet_end: body.quiet_end, rules });
  });

  paintDevices(); paintRules(); paintPrefs();
  (window.NvrPwa ? Promise.resolve() : new Promise((ok) => window.addEventListener('load', ok))).then(refreshDevice);
})();
