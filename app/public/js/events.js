'use strict';
(function () {
  const root = document.getElementById('ev');
  if (!root || !document.getElementById('gallery')) return;
  const $ = (id) => document.getElementById(id);
  const TZ = root.dataset.tz, canLockPage = root.dataset.lock === '1';
  const dt = new Intl.DateTimeFormat('fr-FR', { timeZone: TZ, day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23' });
  const dayFmt = new Intl.DateTimeFormat('en-CA', { timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit' });
  const TYPES = { motion: ['〰', 'Mouvement'], person: ['🧍', 'Personne'], vehicle: ['🚗', 'Véhicule'], animal: ['🐾', 'Animal'], package: ['📦', 'Colis'] };
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  let items = [], more = false, current = null, loadSeq = 0;

  const get = async (u) => { const r = await fetch(u, { headers: { Accept: 'application/json' }, credentials: 'same-origin' }); return r.ok ? r.json() : null; };
  const filters = () => {
    const p = new URLSearchParams();
    if ($('f_cam').value) p.set('camera', $('f_cam').value);
    if ($('f_type').value) p.set('type', $('f_type').value);
    if ($('f_lock').checked) p.set('locked', '1');
    if ($('f_day').value) {                                  // jour LOCAL → bornes UTC
      const [y, m, d] = $('f_day').value.split('-').map(Number);
      const guess = Date.UTC(y, m - 1, d); const off = (ms) => { const q = Object.fromEntries(new Intl.DateTimeFormat('en-CA', { timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23' }).formatToParts(new Date(ms)).map((x) => [x.type, x.value])); return Date.UTC(+q.year, +q.month - 1, +q.day, +q.hour, +q.minute, +q.second) - Math.floor(ms / 1000) * 1000; };
      let a = guess - off(guess); a = guess - off(a);
      let nextGuess = Date.UTC(y, m - 1, d + 1); let b = nextGuess - off(nextGuess); b = nextGuess - off(b);
      p.set('from', new Date(a).toISOString()); p.set('to', new Date(b).toISOString());
    }
    return p;
  };

  function card(e) {
    const el = document.createElement('div'); el.className = 'evcard'; el.dataset.id = e.id; el.tabIndex = 0;
    let img;
    if (e.has_thumb) { img = document.createElement('img'); img.src = '/evenements/' + e.id + '/vignette'; img.loading = 'lazy'; img.alt = ''; } else { img = document.createElement('div'); img.className = 'noimg'; img.textContent = 'pas d\'image'; img.style.cssText = 'display:flex;align-items:center;justify-content:center;color:#9fb0c0;font-size:.75rem'; }
    const cap = document.createElement('div'); cap.className = 'cap';
    const b = document.createElement('b'); b.textContent = (TYPES[e.type] || ['', e.type])[0] + ' ' + e.camera;
    const t = document.createElement('span'); t.textContent = dt.format(new Date(e.start));
    cap.append(b, t);
    if ((e.people && e.people.length) || e.unknown_faces) { const w = document.createElement('span'); w.textContent = '👤 ' + [...(e.people || []), ...(e.unknown_faces ? [e.unknown_faces === 1 ? 'visage inconnu' : e.unknown_faces + ' visages inconnus'] : [])].join(', '); w.style.cssText = 'display:block;font-size:.8rem'; cap.append(w); }   // personnes reconnues (nommées seulement)
    el.append(img, cap);
    if (e.has_thumb && e.bbox && window.NvrBox) window.NvrBox.wrap(img, e.bbox);                       // cadre rouge autour du mouvement
    if (e.locked) { const l = document.createElement('span'); l.className = 'lk'; l.textContent = '🔒'; el.append(l); }
    el.addEventListener('click', () => openDetail(e.id));
    el.addEventListener('keydown', (k) => { if (k.key === 'Enter') openDetail(e.id); });
    return el;
  }

  async function load(reset) {
    const seq = ++loadSeq;                     // une réponse plus ancienne que la dernière demande est ignorée (filtres changés rapidement)
    if (reset) { items = []; $('gallery').replaceChildren(); }
    const p = filters(); if (!reset && items.length) p.set('before_id', items[items.length - 1].id);
    const r = await get('/evenements/liste?' + p); if (seq !== loadSeq) return;
    if (!r) { $('evmsg').textContent = 'Chargement impossible.'; return; }
    r.events.forEach((e) => { items.push(e); $('gallery').append(card(e)); });
    more = r.more; $('more').hidden = !more;
    $('evmsg').textContent = items.length ? '' : 'Aucun événement pour ces filtres.';
  }

  async function openDetail(id) {
    const q = new URLSearchParams(); if ($('f_cam').value) q.set('camera', $('f_cam').value); if ($('f_type').value) q.set('type', $('f_type').value);
    const e = await get('/evenements/' + id + '?' + q); if (!e) return;
    current = e; $('detail').hidden = false;
    $('evclip').hidden = true; $('evclip').pause(); $('evclip').removeAttribute('src'); $('evimgbox').hidden = false;
    const img = $('evimg'); img.alt = 'Image : ' + e.camera;
    if (e.has_image) { img.src = '/evenements/' + e.id + '/image'; img.hidden = false; $('evnoimg').hidden = true; } else { img.removeAttribute('src'); img.hidden = true; $('evnoimg').hidden = false; }   // jamais d'icône d'image cassée
    const box = $('evbox');
    if (e.bbox) { const [x, y, w, h] = e.bbox; const r = $('evrect'); r.setAttribute('x', x); r.setAttribute('y', y); r.setAttribute('width', w); r.setAttribute('height', h); box.removeAttribute('hidden'); } else box.setAttribute('hidden', ''); // SVG : pas de propriété « hidden », seulement l'attribut
    const dur = e.end ? Math.max(1, Math.round((Date.parse(e.end) - Date.parse(e.start)) / 1000)) + ' s' : 'en cours';
    $('evtitle').textContent = (TYPES[e.type] || ['', e.type])[1] + ' · ' + e.camera + ' · ' + dt.format(new Date(e.start)) + ' · ' + dur + (e.confidence ? ' · confiance ' + e.confidence + ' %' : '') + ((e.people && e.people.length) ? ' · ' + e.people.join(', ') : '');
    // Analyse par IA : étiquettes reconnues et description (texte brut, via textContent : jamais interprétée). Mention « IA » seulement si l'IA a vraiment répondu.
    const aiBox = $('evai');
    if (aiBox) {
      const names = { person: 'personne', vehicle: 'véhicule', animal: 'animal', package: 'colis' };
      const found = e.labels ? Object.keys(names).filter((k) => e.labels[k]).map((k) => names[k]) : [];
      if (e.ai === 'done' || e.ai === 'none') { aiBox.hidden = false; aiBox.textContent = 'IA' + (e.ai_model ? ' (' + e.ai_model + ')' : '') + ' : ' + (found.length ? found.join(', ') : 'aucun objet reconnu') + (e.description ? ' — ' + e.description : ''); }
      else if (e.ai === 'pending') { aiBox.hidden = false; aiBox.textContent = 'Analyse par IA en cours…'; }
      else aiBox.hidden = true;
    }
    $('evclipbtn').hidden = !e.has_clip; $('evclipbtn').textContent = 'Clip';
    $('evprev').disabled = !e.prev_id; $('evnext').disabled = !e.next_id;
    $('evreplay').href = '/lecture?camera=' + e.camera_id + '&t=' + encodeURIComponent(new Date(Date.parse(e.start) - 5000).toISOString());
    const lk = $('evlock'); lk.hidden = !(canLockPage && e.can_lock); lk.textContent = e.locked ? '🔒 Déverrouiller' : 'Verrouiller';
  }
  const closeDetail = () => { $('detail').hidden = true; $('evclip').pause(); $('evclip').removeAttribute('src'); current = null; };

  $('evclose').addEventListener('click', closeDetail);
  $('evprev').addEventListener('click', () => current && current.prev_id && openDetail(current.prev_id));
  $('evnext').addEventListener('click', () => current && current.next_id && openDetail(current.next_id));
  $('evclipbtn').addEventListener('click', () => {
    const v = $('evclip'); const showClip = v.hidden;
    v.hidden = !showClip; $('evimgbox').hidden = showClip; $('evclipbtn').textContent = showClip ? 'Image' : 'Clip';
    if (showClip) { v.src = '/evenements/' + current.id + '/clip'; v.play().catch(() => {}); } else { v.pause(); }
  });
  $('evlock').addEventListener('click', async () => {
    const r = await fetch('/evenements/' + current.id + '/verrou', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify({ locked: !current.locked }), credentials: 'same-origin' });
    if (r.ok) { const id = current.id; await openDetail(id); const c = items.find((x) => x.id === id); if (c) c.locked = current.locked; load(true); }
  });
  ['f_cam', 'f_type', 'f_day', 'f_lock'].forEach((id) => $(id).addEventListener('change', () => load(true)));
  $('more').addEventListener('click', () => load(false));
  document.addEventListener('keydown', (k) => { if ($('detail').hidden) return; if (k.key === 'Escape') closeDetail(); if (k.key === 'ArrowLeft' && current && current.prev_id) openDetail(current.prev_id); if (k.key === 'ArrowRight' && current && current.next_id) openDetail(current.next_id); });
  load(true);
  window.NvrEvents = { get state() { return { count: items.length, open: current && current.id }; }, reload: () => load(true) };
})();
