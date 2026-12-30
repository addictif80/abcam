'use strict';
(function () {
  const root = document.getElementById('live');
  if (!root || !document.getElementById('grid')) return;
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const $ = (id) => document.getElementById(id);
  const cams = JSON.parse(root.dataset.cameras);
  const byId = new Map(cams.map((c) => [c.id, c]));
  let layouts = JSON.parse(root.dataset.layouts);
  const saved = (() => { try { return JSON.parse(localStorage.getItem('nvr.live') || '{}'); } catch (e) { return {}; } })();

  let size = [1, 4, 6, 9, 16].includes(saved.size) ? saved.size : (cams.length === 1 ? 1 : 4);
  let layoutId = saved.layoutId || '';
  let order = cams.map((c) => c.id);
  let page = 0, editing = false, selected = null, players = [], fullPlayer = null;

  const STATES = { connecting: ['Connexion…', 'warn'], webrtc: ['Direct', 'ok'], mse: ['Direct (MSE)', 'ok'], offline: ['Hors ligne', 'bad'] };
  // Diagnostic de lecture : lisible sur téléphone (les infobulles n'y existent pas). Montre, par case, le mode (WebRTC / MSE), la raison d'un repli et le codec négocié.
  function diagText() {
    const rows = players.map((p) => {
      const v = p.video; const w = v.videoWidth ? v.videoWidth + '×' + v.videoHeight : 'aucune image';
      return p.src + ' : ' + (p.mode || '?') + ' · ' + w + (v.dataset.rtcCodec ? ' · ' + v.dataset.rtcCodec : '') + (p._why ? '\n    raison : ' + p._why : '');
    });
    return 'WebRTC ' + (window.NvrPlayer.rtcAllowed() ? 'autorisé' : 'mis de côté sur cet appareil (repli en MSE)') + ' · ' + (navigator.userAgent.match(/(Chrome|Firefox|Safari|Edg)\/[\d.]+/g) || []).slice(-1).join('') + '\n' + (rows.join('\n') || 'aucune case');
  }
  const badge = (el, s, detail) => { const [t, c] = STATES[s] || STATES.connecting; el.textContent = t; el.className = 'badge ' + c; el.title = detail ? 'Raison : ' + detail : ''; };
  const api = async (method, url, body) => {
    const r = await fetch(url, { method, headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json', 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined, credentials: 'same-origin' });
    return { ok: r.ok, data: await r.json().catch(() => null) };
  };
  const persist = () => localStorage.setItem('nvr.live', JSON.stringify({ size, layoutId }));

  function applyLayout() {
    const l = layouts.find((x) => String(x.id) === String(layoutId));
    const all = cams.map((c) => c.id);
    if (l) { size = l.size; order = l.cells.filter((i) => byId.has(i)).concat(all.filter((i) => !l.cells.includes(i))); }
    else order = all;
    page = 0;
  }
  function fillLayoutSelect() {
    const sel = $('layouts'); sel.replaceChildren(new Option('Disposition par défaut', ''));
    layouts.forEach((l) => sel.append(new Option(l.name, l.id)));
    if (!layouts.some((l) => String(l.id) === String(layoutId))) layoutId = '';
    sel.value = layoutId; $('del').hidden = !layoutId; $('size').value = String(size);
  }

  function cols() { return size === 1 ? 1 : size === 4 ? 2 : size === 6 ? (window.innerWidth >= 700 ? 3 : 2) : size === 9 ? 3 : 4; }

  function stopGrid() { players.forEach((p) => p.stop()); players = []; }

  // ---- son : coupé par défaut ; un seul à la fois dans la grille ; le bouton n'apparaît que si la caméra a du son -----------------------------------------------
  const icon = (name) => { const s = document.createElementNS('http://www.w3.org/2000/svg', 'svg'); s.setAttribute('class', 'ic'); const u = document.createElementNS('http://www.w3.org/2000/svg', 'use'); u.setAttribute('href', '#i-' + name); s.append(u); return s; };
  const paintSnd = (btn, on, who) => { btn.setAttribute('aria-pressed', on ? 'true' : 'false'); btn.setAttribute('aria-label', (on ? 'Couper le son' : 'Activer le son') + (who ? ' de ' + who : '')); btn.replaceChildren(icon(on ? 'sound' : 'mute')); };
  function soundTo(camId) {                                                       // appelé par un clic : active le son de cette caméra, coupe toutes les autres (camId = null : tout couper)
    players.forEach((q) => { const on = q.camId === camId; q.setMuted(!on); paintSnd(q.sndBtn, on, q.camName); });
  }

  function render() {
    stopGrid();
    const grid = $('grid'); grid.replaceChildren();
    const pages = Math.max(1, Math.ceil(order.length / size)); page = Math.min(page, pages - 1);
    grid.style.gridTemplateColumns = 'repeat(' + cols() + ', minmax(0, 1fr))';
    order.slice(page * size, page * size + size).forEach((id) => {
      const cam = byId.get(id);
      const v = document.createElement('video'); v.muted = true; v.autoplay = true; v.playsInline = true; v.disablePictureInPicture = true; v.setAttribute('playsinline', '');
      const name = document.createElement('span'); name.textContent = cam.name;
      const st = document.createElement('span'); st.className = 'badge'; badge(st, 'connecting');
      const lbl = document.createElement('div'); lbl.className = 'lbl'; lbl.append(name, st);
      const tile = document.createElement('div'); tile.className = 'tile' + (editing ? ' editing' : ''); tile.dataset.id = id; tile.setAttribute('role', 'listitem');
      const snd = document.createElement('button'); snd.type = 'button'; snd.className = 'snd'; snd.hidden = true; paintSnd(snd, false, cam.name);
      snd.addEventListener('click', (e) => { e.stopPropagation(); const on = snd.getAttribute('aria-pressed') !== 'true'; soundTo(on ? id : null); });
      tile.append(v, lbl, snd);
      tile.addEventListener('click', () => onTile(id));
      if (editing) {
        tile.draggable = true;
        tile.addEventListener('dragstart', (e) => { e.dataTransfer.setData('text/plain', String(id)); });
        tile.addEventListener('dragover', (e) => e.preventDefault());
        tile.addEventListener('drop', (e) => { e.preventDefault(); swap(Number(e.dataTransfer.getData('text/plain')), id); });
      }
      if (id === selected) tile.classList.add('sel');
      grid.append(tile);
      // Flux secondaire en grille ; principal si une seule case ou si la case est grande.
      const kind = (size === 1 || tile.clientWidth >= 900) ? 'main' : 'sub';
      const p = new window.NvrPlayer.LivePlayer(v, id, kind, (s, d) => badge(st, s, d));
      p.camId = id; p.camName = cam.name; p.sndBtn = snd; p.onAudio = (a) => { snd.hidden = !a; };
      players.push(p); if (!document.hidden && $('full').hidden) p.start();
    });
    $('page').textContent = 'Page ' + (page + 1) + ' / ' + pages;
    $('prev').disabled = page === 0; $('next').disabled = page >= pages - 1;
    $('edit').textContent = editing ? 'Terminer' : 'Réorganiser';
    persist();
  }

  function swap(a, b) {
    const i = order.indexOf(a), j = order.indexOf(b);
    if (i < 0 || j < 0 || i === j) return;
    [order[i], order[j]] = [order[j], order[i]]; selected = null; render();
  }
  function onTile(id) {
    if (editing) { if (selected === null) { selected = id; render(); } else if (selected === id) { selected = null; render(); } else swap(selected, id); return; }
    openFull(id);
  }

  // ------------------------------- PTZ (plein écran) : joystick tactile, zoom, positions ------------------------------
  let ptzCam = null, ptzTimer = null, ptzCur = { pan: 0, tilt: 0, zoom: 0 }, ptzManage = false, ptzInfo = null;
  const ptzNote = (msg) => { const e = $('ptzerr'); if (e) e.textContent = msg; };
  const ptzSend = async () => {
    const r = await api('POST', '/ptz/' + ptzCam + '/move', ptzCur);
    // Une commande refusée par la caméra doit se voir (sinon le joystick « ne fait rien » sans explication).
    ptzNote(r.ok ? '' : 'PTZ : ' + ((r.data && (r.data.error || r.data.message)) || ('erreur ' + r.status)));
  };
  function ptzStart() { if (!ptzTimer) { ptzSend(); ptzTimer = setInterval(ptzSend, 600); } }
  function ptzEnd() {
    if (!ptzTimer && ptzCur.pan === 0 && ptzCur.tilt === 0 && ptzCur.zoom === 0) return;
    clearInterval(ptzTimer); ptzTimer = null; ptzCur = { pan: 0, tilt: 0, zoom: 0 };
    if (ptzCam) api('POST', '/ptz/' + ptzCam + '/stop');
    $('knob').style.left = '50%'; $('knob').style.top = '50%';
  }
  function bindPad() {
    const pad = $('pad'), knob = $('knob'); let active = false, lastSend = 0;
    const upd = (e) => {
      const r = pad.getBoundingClientRect(), R = r.width / 2;
      let x = (e.clientX - r.left - R) / R, y = (e.clientY - r.top - R) / R; const n = Math.hypot(x, y);
      if (n > 1) { x /= n; y /= n; }
      knob.style.left = (50 + x * 35) + '%'; knob.style.top = (50 + y * 35) + '%';
      const dz = (v) => (Math.abs(v) < 0.15 ? 0 : Math.round(v * 100) / 100);
      ptzCur = { pan: dz(x), tilt: dz(-y), zoom: 0 };
    };
    pad.addEventListener('pointerdown', (e) => { active = true; pad.setPointerCapture(e.pointerId); upd(e); ptzStart(); e.preventDefault(); });
    // Envoi immédiat seulement si la direction change nettement (et au plus 4 fois par seconde) ; le renouvellement régulier fait le reste.
    let sent = { pan: 0, tilt: 0 };
    pad.addEventListener('pointermove', (e) => {
      if (!active) return; upd(e);
      const changed = Math.hypot(ptzCur.pan - sent.pan, ptzCur.tilt - sent.tilt) > 0.25;
      if (changed && Date.now() - lastSend > 250) { lastSend = Date.now(); sent = { pan: ptzCur.pan, tilt: ptzCur.tilt }; ptzSend(); }
    });
    const end = () => { active = false; ptzEnd(); };
    ['pointerup', 'pointercancel', 'lostpointercapture'].forEach((t) => pad.addEventListener(t, end));
    [['zin', 0.6], ['zout', -0.6]].forEach(([id, z]) => {
      const b = $(id);
      b.addEventListener('pointerdown', (e) => { b.setPointerCapture(e.pointerId); ptzCur = { pan: 0, tilt: 0, zoom: z }; ptzStart(); e.preventDefault(); });
      ['pointerup', 'pointercancel', 'lostpointercapture'].forEach((t) => b.addEventListener(t, ptzEnd));
    });
  }
  async function loadPtz(id) {
    $('ptz').hidden = true; ptzInfo = null; ptzCam = id;
    const r = await api('GET', '/ptz/' + id + '/info');
    if (!r.ok || ptzCam !== id || !r.data.can_ptz) return;
    ptzNote(r.data.error ? 'PTZ indisponible : ' + r.data.error : '');
    ptzInfo = r.data; const c = r.data.caps;
    $('pad').hidden = !c.pan_tilt; $('zoombtns').hidden = !c.zoom; $('presetbox').hidden = !c.presets;
    $('ptz').hidden = !(c.pan_tilt || c.zoom || c.presets || r.data.error); $('ptztoggle').hidden = $('ptz').hidden; renderPresets(); loadPatrols();
    loadLight(id);
  }
  // ---- Lumière et sirène (caméras Tapo) : n'apparaissent que si la caméra confirme la fonction ----
  let lightCam = null, lightOn = false, sirenOn = false, lightTimer = null, sirenTimer = null;
  const lmsg = (t) => { $('lightmsg').textContent = t || ''; };
  async function loadLight(id) {
    lightCam = id; $('lightbox').hidden = true; lmsg('');
    const r = await api('GET', '/light/' + id + '/info'); if (!r.ok || lightCam !== id) return;
    const d = r.data; if (!d.available) return;
    lightOn = d.on === true; sirenOn = false;
    $('lton').hidden = !d.light; $('ltdur').hidden = !d.light; $('siren').hidden = !d.siren; $('lightbox').hidden = false; paintLight();
    $('ptz').hidden = false; $('ptztoggle').hidden = false;                                  // une caméra fixe avec projecteur affiche quand même ses commandes
  }
  function paintLight() { $('ltlabel').textContent = lightOn ? 'Éteindre la lumière' : 'Allumer la lumière'; $('lton').setAttribute('aria-pressed', lightOn ? 'true' : 'false'); $('sirenlabel').textContent = sirenOn ? 'Arrêter la sirène' : 'Sirène'; }
  async function lightCmd(what, on, seconds) {
    const id = lightCam; if (!id) return null; lmsg('…');
    const r = await api('POST', '/light/' + id + '/' + (what === 'light' ? 'lumiere' : 'sirene'), { on, seconds });
    if (!r.ok) { lmsg(r.data.message || 'Commande refusée.'); return null; }
    lmsg(''); return r.data;
  }
  $('lton').addEventListener('click', async () => {
    const want = !lightOn; const r = await lightCmd('light', want, want ? Number($('ltdur').value) : null); if (!r) return;
    lightOn = want; clearTimeout(lightTimer); if (want) lightTimer = setTimeout(() => { lightOn = false; paintLight(); }, (r.off_in || 0) * 1000); paintLight(); if (want) lmsg('Extinction automatique dans ' + Math.round((r.off_in || 0) / 60 * 10) / 10 + ' min');
  });
  $('siren').addEventListener('click', async () => {
    if (!sirenOn && !confirm('Déclencher la sirène de la caméra (15 secondes) ?')) return;
    const want = !sirenOn; const r = await lightCmd('siren', want, want ? 15 : null); if (!r) return;
    sirenOn = want; clearTimeout(sirenTimer); if (want) sirenTimer = setTimeout(() => { sirenOn = false; paintLight(); }, (r.off_in || 15) * 1000); paintLight();
  });
  function renderPresets() {
    const box = $('plist'); box.replaceChildren(); if (!ptzInfo) return;
    ptzInfo.presets.forEach((p) => {
      const item = document.createElement('div'); item.className = 'pitem';
      let img;
      if (p.has_thumb) { img = document.createElement('img'); img.src = '/ptz/presets/' + p.id + '/thumb'; img.alt = p.name; } else { img = document.createElement('div'); img.className = 'noimg'; }
      img.addEventListener('click', () => api('POST', '/ptz/presets/' + p.id + '/goto'));
      const label = document.createElement('div'); label.className = p.is_rest ? 'rest' : ''; label.textContent = (p.is_rest ? '★ ' : '') + p.name;
      item.append(img, label);
      if (ptzManage) {
        const star = document.createElement('button'); star.className = 'sec x'; star.textContent = p.is_rest ? '★' : '☆'; star.title = 'Position de repos'; star.style.right = '1.8rem';
        star.addEventListener('click', async () => { await api('POST', '/ptz/presets/' + p.id + '/repos'); if (ptzCam) loadPtz(ptzCam); });
        const del = document.createElement('button'); del.className = 'sec x'; del.textContent = '✕'; del.title = 'Supprimer';
        del.addEventListener('click', async () => { if (confirm('Supprimer la position « ' + p.name + ' » ?')) { await api('POST', '/ptz/presets/' + p.id + '/supprimer'); if (ptzCam) loadPtz(ptzCam); } });
        item.append(star, del);
      }
      box.append(item);
    });
  }
  // ---- Patrouilles --------------------------------------------------------------------------------------------------------
  const DAYS = ['Lun', 'Mar', 'Mer', 'Jeu', 'Ven', 'Sam', 'Dim'];
  let patrolData = null, editingId = null;
  const mk = (tag, props, ...kids) => { const e = document.createElement(tag); Object.assign(e, props || {}); kids.forEach((k) => e.append(k)); return e; };
  const STATE_TXT = { running: ['En cours', 'ok'], suspended: ['Suspendue', 'warn'], outside: ['Hors plage', ''], error: ['Erreur caméra', 'bad'], idle: ['Aucune', ''], unknown: ['État inconnu', 'warn'] };
  async function loadPatrols() {
    if (!ptzCam || !ptzInfo || !ptzInfo.caps.presets) { $('patrolbox').hidden = true; return; }
    const r = await api('GET', '/ptz/' + ptzCam + '/patrols'); if (!r.ok) return;
    patrolData = r.data; $('patrolbox').hidden = false; renderPatrols();
    $('rs_resume').value = r.data.settings.resume_s; $('rs_rest').value = r.data.settings.rest_after_s;
  }
  function renderPatrols() {
    const st = patrolData.status || {}; const [t, c] = STATE_TXT[st.mode] || STATE_TXT.unknown;
    $('patrolstate').className = 'badge ' + c; $('patrolstate').textContent = t + (st.mode === 'suspended' ? ' (' + st.resume_in + ' s)' : '') + (st.patrol ? ' · ' + st.patrol : '');
    const box = $('patrollist'); box.replaceChildren();
    patrolData.patrols.forEach((p) => {
      const sw = mk('input', { type: 'checkbox', checked: p.enabled, style: 'width:auto;flex:0', title: 'Activer' });
      sw.addEventListener('change', async () => { await api('POST', '/ptz/patrols/' + p.id + '/etat', { enabled: sw.checked }); loadPatrols(); });
      const edit = mk('button', { className: 'sec sm', type: 'button', textContent: 'Modifier' }); edit.addEventListener('click', () => openEditor(p));
      const del = mk('button', { className: 'sec sm', type: 'button', textContent: '✕' });
      del.addEventListener('click', async () => { if (confirm('Supprimer la patrouille « ' + p.name + ' » ?')) { await api('POST', '/ptz/patrols/' + p.id + '/supprimer'); loadPatrols(); } });
      box.append(mk('div', { className: 'row' }, sw, mk('span', { style: 'flex:3', textContent: p.name + ' (' + p.steps.length + ' étape' + (p.steps.length > 1 ? 's' : '') + ')' }), edit, del));
    });
  }
  function presetSelect(sel) {
    const s = mk('select', { style: 'flex:2' }); ptzInfo.presets.forEach((p) => s.append(new Option(p.name, p.id))); if (sel) s.value = sel; return s;
  }
  function addStep(step) {
    const row = mk('div', { className: 'row' }); const s = presetSelect(step && step.preset_id);
    const d = mk('input', { type: 'number', min: 3, max: 3600, value: step ? step.dwell_s : 15, style: 'flex:1', title: 'Pause (s)' });
    const x = mk('button', { type: 'button', className: 'sec sm', textContent: '✕' }); x.addEventListener('click', () => row.remove());
    row.append(s, d, mk('span', { className: 'muted', textContent: 's' }), x); $('pe_steps').append(row);
  }
  function addWin(w) {
    const row = mk('div', { className: 'row' }); row.dataset.win = '1';
    DAYS.forEach((n, i) => { const cb = mk('input', { type: 'checkbox', checked: w ? w.days.includes(i + 1) : i < 5, style: 'width:auto;flex:0' }); cb.dataset.day = i + 1; row.append(mk('label', { style: 'margin:0;font-weight:400;font-size:.8rem;display:flex;align-items:center;gap:.15rem' }, cb, n)); });
    const a = mk('input', { type: 'time', value: w ? w.start : '08:00', style: 'flex:1' }), b = mk('input', { type: 'time', value: w ? w.end : '18:00', style: 'flex:1' });
    const x = mk('button', { type: 'button', className: 'sec sm', textContent: '✕' }); x.addEventListener('click', () => row.remove());
    row.append(a, mk('span', { textContent: '→' }), b, x); $('pe_wins').append(row);
  }
  function openEditor(p) {
    if (!ptzInfo.presets.length) { alert('Mémorisez d\'abord au moins une position.'); return; }
    editingId = p ? p.id : null; $('pe_name').value = p ? p.name : ''; $('pe_speed').value = p && p.speed ? String(p.speed) : '';
    $('pe_steps').replaceChildren(); $('pe_wins').replaceChildren(); (p ? p.steps : [null, null]).forEach(addStep); (p ? p.windows : [null]).forEach(addWin);
    $('pe_msg').textContent = ''; $('pedit').hidden = false;
  }
  $('pnew').addEventListener('click', () => openEditor(null));
  $('pe_addstep').addEventListener('click', () => addStep(null)); $('pe_addwin').addEventListener('click', () => addWin(null));
  $('pe_cancel').addEventListener('click', () => { $('pedit').hidden = true; });
  $('pedit').addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = {
      id: editingId, name: $('pe_name').value.trim(), speed: $('pe_speed').value ? Number($('pe_speed').value) : null, enabled: true,
      steps: [...$('pe_steps').children].map((r) => ({ preset_id: Number(r.querySelector('select').value), dwell_s: Number(r.querySelector('input').value) })),
      windows: [...$('pe_wins').children].map((r) => ({ days: [...r.querySelectorAll('input[type=checkbox]')].filter((c) => c.checked).map((c) => Number(c.dataset.day)), start: r.querySelectorAll('input[type=time]')[0].value, end: r.querySelectorAll('input[type=time]')[1].value })),
    };
    const r = await api('POST', '/ptz/' + ptzCam + '/patrols', body);
    if (!r.ok) { const errs = r.data && r.data.errors ? Object.values(r.data.errors).flat().join(' ') : ''; $('pe_msg').textContent = errs || (r.data && (r.data.message || r.data.error)) || 'Enregistrement impossible.'; return; }
    $('pedit').hidden = true; loadPatrols();
  });
  $('rs_save').addEventListener('click', async () => {
    const r = await api('POST', '/ptz/' + ptzCam + '/reglages', { resume_s: Number($('rs_resume').value), rest_after_s: Number($('rs_rest').value) });
    if (!r.ok) alert('Réglages refusés : ' + ((r.data && r.data.message) || 'valeurs invalides')); 
  });
  setInterval(() => { if (ptzCam && ptzInfo && !$('patrolbox').hidden && !document.hidden) loadPatrols(); }, 5000);

  // Saisie du nom dans la page (pas de prompt() : il fait quitter le plein écran et il est peu adapté au mobile)
  $('psave').addEventListener('click', () => { $('pform').hidden = !$('pform').hidden; if (!$('pform').hidden) $('pname').focus(); });
  $('pform').addEventListener('submit', async (e) => {
    e.preventDefault();
    const name = $('pname').value.trim(); if (!name || !ptzCam) return;
    const r = await api('POST', '/ptz/' + ptzCam + '/presets', { name });
    $('pmsg').textContent = r.ok ? '' : ((r.data && (r.data.error || r.data.message)) || 'Enregistrement impossible.');
    if (r.ok) { $('pname').value = ''; $('pform').hidden = true; if (ptzCam) loadPtz(ptzCam); }
  });
  $('pmanage').addEventListener('click', () => { ptzManage = !ptzManage; $('pmanage').textContent = ptzManage ? 'Terminer' : 'Gérer'; renderPresets(); });
  bindPad();

  let fullId = null;
  function openFull(id) {
    fullId = id;
    stopGrid(); $('full').hidden = false; $('fulltitle').textContent = byId.get(id).name;
    const v = $('fullvideo'); const st = $('fullstate'); badge(st, 'connecting');
    fullPlayer = new window.NvrPlayer.LivePlayer(v, id, 'main', (s, d) => badge(st, s, d));
    v.muted = true; paintSnd($('fullsnd'), false, byId.get(id).name); $('fullsnd').hidden = true; fullPlayer.onAudio = (a) => { $('fullsnd').hidden = !a; };
    fullPlayer.start();
    if ($('full').requestFullscreen) $('full').requestFullscreen().catch(() => {});
    // Téléphone en paysage : l'image d'abord, commandes repliées (bouton « Commandes » pour les afficher)
    if (window.matchMedia('(orientation: landscape) and (max-height: 520px)').matches) $('ptz').classList.add('collapsed');
    loadPtz(id);
  }
  $('ptztoggle').addEventListener('click', () => { $('ptz').classList.toggle('collapsed'); ptzEnd(); });
  function closeFull() {
    fullId = null;
    lightCam = null; $('lightbox').hidden = true; clearTimeout(lightTimer); clearTimeout(sirenTimer);
    ptzEnd(); ptzCam = null; $('ptz').hidden = true; $('ptztoggle').hidden = true; $('ptz').classList.remove('collapsed');
    if (fullPlayer) { fullPlayer.stop(); fullPlayer = null; }
    $('fullsnd').hidden = true;
    $('full').hidden = true;
    if (document.fullscreenElement) document.exitFullscreen().catch(() => {});
    render();
  }
  $('fullclose').addEventListener('click', closeFull);
  $('fullsnd').addEventListener('click', () => { if (!fullPlayer) return; const on = $('fullsnd').getAttribute('aria-pressed') !== 'true'; fullPlayer.setMuted(!on); paintSnd($('fullsnd'), on, byId.get(fullId) && byId.get(fullId).name); });
  if ($('diag')) $('diag').addEventListener('click', () => { const b = $('diagbox'); b.hidden = !b.hidden; if (!b.hidden) { b.textContent = diagText(); b.dataset.t = setInterval(() => { if (b.hidden) clearInterval(b.dataset.t); else b.textContent = diagText(); }, 2000); } });
  // Battement d'usage (statistiques de visionnage) : une fois par minute, les caméras réellement affichées, onglet visible seulement.
  const ping = () => {
    if (document.hidden) return;
    const ids = fullId ? [fullId] : order.slice(page * size, page * size + size);
    if (ids.length) fetch('/usage/ping', { method: 'POST', headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ cameras: ids }), credentials: 'same-origin' }).catch(() => {});
  };
  setTimeout(ping, 4000); setInterval(ping, 60000);

  $('size').addEventListener('change', (e) => { size = Number(e.target.value); page = 0; render(); });
  $('layouts').addEventListener('change', (e) => { layoutId = e.target.value; applyLayout(); fillLayoutSelect(); render(); });
  $('edit').addEventListener('click', () => { editing = !editing; selected = null; render(); });
  $('prev').addEventListener('click', () => { page = Math.max(0, page - 1); render(); });
  $('next').addEventListener('click', () => { page += 1; render(); });
  $('save').addEventListener('click', async () => {
    const cur = layouts.find((l) => String(l.id) === String(layoutId));
    const name = (prompt('Nom de la disposition', cur ? cur.name : '') || '').trim();
    if (!name) return;
    const r = await api('POST', '/live/layouts', { name, size, cells: order });
    if (!r.ok) { alert((r.data && r.data.message) || 'Enregistrement impossible.'); return; }
    layouts = r.data; layoutId = (layouts.find((l) => l.name === name) || {}).id || ''; fillLayoutSelect(); render();
  });
  $('del').addEventListener('click', async () => {
    if (!layoutId || !confirm('Supprimer cette disposition ?')) return;
    const r = await api('POST', '/live/layouts/' + layoutId + '/supprimer');
    if (r.ok) { layouts = r.data; layoutId = ''; applyLayout(); fillLayoutSelect(); render(); }
  });

  // Économie de bande passante : flux coupés quand l'onglet est caché plus de 15 s.
  let hideTimer = null;
  document.addEventListener('visibilitychange', () => {
    clearTimeout(hideTimer);
    if (document.hidden) ptzEnd();
    if (document.hidden) hideTimer = setTimeout(() => { players.forEach((p) => p.stop()); if (fullPlayer) fullPlayer.stop(); }, 15000);
    else if ($('full').hidden) render(); else if (fullPlayer) fullPlayer.start();
  });
  window.addEventListener('resize', (() => { let t; return () => { clearTimeout(t); t = setTimeout(() => { if ($('full').hidden) render(); }, 300); }; })());

  /** Mise en évidence de la case d'une caméra où un événement vient d'être détecté (appelée par les événements, phase 2). */
  function highlight(camId) {
    const i = order.indexOf(Number(camId)); if (i < 0) return;
    if (Math.floor(i / size) !== page && $('full').hidden) { page = Math.floor(i / size); render(); }
    const t = document.querySelector('.tile[data-id="' + Number(camId) + '"]');
    if (t) { t.classList.add('hl'); setTimeout(() => t.classList.remove('hl'), 8000); }
  }
  window.NvrLive = { highlight };
  // Nouveaux événements → la case de la caméra concernée est mise en évidence (8 s). Sondage léger toutes les 4 s, onglet visible seulement.
  let lastEventId = null;
  async function pollEvents() {
    if (document.hidden) return;
    const r = await api('GET', '/evenements/recents' + (lastEventId === null ? '' : '?since_id=' + lastEventId));
    if (!r.ok) return;
    if (lastEventId !== null) r.data.events.forEach((e) => highlight(e.camera_id));
    lastEventId = r.data.last_id;
  }
  pollEvents(); setInterval(pollEvents, 4000);

  applyLayout(); if (!layoutId) { /* garde la taille mémorisée */ } fillLayoutSelect(); $('size').value = String(size); render();
  // Lien depuis la vue d'ensemble / une notification : /?camera=ID ouvre directement cette caméra en plein écran.
  { const q = Number(new URLSearchParams(location.search).get('camera')); if (q && byId.has(q)) openFull(q); }
})();
