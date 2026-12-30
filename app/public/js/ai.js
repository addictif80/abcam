'use strict';
/* Écran « Analyse par IA » (super-administrateur) : réglages, test, activation par caméra avec reconnaissance de l'envoi à un tiers. */
(function () {
  const root = document.getElementById('ai');
  if (!root) return;
  const $ = (id) => document.getElementById(id);
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const cameras = JSON.parse(root.dataset.cameras);
  async function post(url, body) {
    const r = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify(body), credentials: 'same-origin' });
    let data = {}; try { data = await r.json(); } catch (e) { /* corps vide */ }
    return { status: r.status, data };
  }
  const el = (tag, props, ...kids) => { const e = Object.assign(document.createElement(tag), props || {}); kids.forEach((k) => e.append(k)); return e; };
  const show = (box, ok, text) => { box.replaceChildren(el('div', { className: ok ? '' : 'err', textContent: (ok ? '✔ ' : '✘ ') + text })); };
  // Fournisseur ENREGISTRÉ (celui qui s'applique aux caméras) ; la liste déroulante ne le change qu'à l'enregistrement.
  let provider = root.dataset.provider === 'local' ? 'local' : '1min';
  const settings = () => ({ enabled: $('a_enabled').checked, provider: $('a_provider').value, model: $('a_model').value.trim(), daily_quota: Number($('a_quota').value || 0), api_key: $('a_key').value.trim() || null,
    local_model: $('a_lmodel').value, local_conf: Number($('a_lconf').value || 45) });
  const sections = () => {
    const local = $('a_provider').value === 'local';
    $('p-local').hidden = !local; $('info-local').hidden = !local; $('p-1min').hidden = local; $('warn-1min').hidden = local;
  };
  $('a_provider').addEventListener('change', sections);

  $('a_save').addEventListener('click', async () => {
    const r = await post('/admin/ia/reglages', settings());
    if (r.status === 200) {
      show($('a_msg'), true, 'Réglages enregistrés.' + (r.data.needs_ack ? ' ' + r.data.needs_ack + ' caméra(s) n\'enverront rien tant que vous n\'aurez pas reconnu, pour chacune, l\'envoi d\'images à un tiers (section « Par caméra »).' : ''));
      $('a_key').value = ''; provider = $('a_provider').value; root.dataset.provider = provider;
      $('a_cams').replaceChildren(...cameras.map(card));                                 // les cases de reconnaissance dépendent du fournisseur
    } else show($('a_msg'), false, r.data.message || Object.values(r.data.errors || {}).flat().join(' ') || 'Refusé.');
  });
  $('a_test').addEventListener('click', async () => {
    $('a_msg').textContent = 'Test en cours…';
    const s = settings();
    if (s.provider === 'local') {
      const l = await post('/admin/ia/test', { provider: 'local', local_model: s.local_model });
      if (l.data.ok) show($('a_msg'), true, 'Modèle local chargé et vérifié (' + l.data.model + ') : une analyse prend ' + l.data.latency_ms + ' ms. Rien n\'est sorti de la machine.');
      else show($('a_msg'), false, l.data.message || 'Échec.');
      return;
    }
    const r = await post('/admin/ia/test', { model: s.model, api_key: s.api_key });
    if (r.status === 422) show($('a_msg'), false, 'Modèle invalide.');
    else if (r.data.ok) show($('a_msg'), true, 'Connexion à 1min.ai réussie (' + r.data.model + ', ' + r.data.latency_ms + ' ms)' + (r.data.credit_limit ? ' · crédits ' + r.data.credit_used + ' / ' + r.data.credit_limit : '') + '. Aucune image envoyée pour ce test.');
    else show($('a_msg'), false, r.data.message || 'Échec.');
  });

  const ago = (iso) => new Date(iso).toLocaleString('fr-FR', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
  const ACTION = { lower: 'sensibilité abaissée', raise: 'sensibilité remontée', revert: 'baisse annulée (détections réelles en chute)', mask: 'zone ignorée' };
  /** Fausses alertes, sensibilité, proposition en attente, zone suspecte, historique : tout ce que l'administrateur doit voir pour décider. */
  function tuneBox(c) {
    const t = c.tune, box = el('div', { className: 'tunebox', style: 'margin:.3rem 0' });
    const w = t.week;
    box.append(el('div', { className: 'muted', style: 'font-size:.86rem' }, w.judged ? 'Fausses alertes sur 7 jours : ' + w.rate + ' % (' + w.none + ' sur ' + w.judged + ' événements jugés par l\'IA). ' : 'Pas encore d\'événements jugés par l\'IA sur 7 jours. ',
      (t.held ? t.held + ' alerte(s) retenue(s) par l\'IA sur 7 jours. ' : ''), 'Sensibilité actuelle : ' + t.sensitivity + '/10' + (t.baseline && t.baseline !== t.sensitivity ? ' (votre réglage : ' + t.baseline + ')' : '') + (t.detect ? '' : ' — détection désactivée') + '.'));
    const act = async (cam, action, el2) => { const r = await post('/admin/ia/cameras/' + cam + '/decision', { action }); if (r.status === 200) { c.tune = r.data.tune; box.replaceWith(tuneBox(c)); } else el2.textContent = r.data.message || 'Refusé.'; };
    if (t.pending) {
      const m = el('span', { className: 'muted' }); const p = t.pending;
      box.append(el('div', { className: 'card', style: 'margin:.4rem 0;border-color:var(--accline)' }, el('div', null, el('b', null, 'Proposition : '), 'sensibilité ' + p.from + ' → ' + p.to + ' — ' + p.detail + '.'),
        el('div', { className: 'row', style: 'gap:.4rem;margin-top:.4rem' }, el('button', { type: 'button', className: 'sm', style: 'margin:0', textContent: 'Appliquer', onclick: () => act(c.id, 'apply', m) }), el('button', { type: 'button', className: 'sec sm', style: 'margin:0', textContent: 'Ignorer', onclick: () => act(c.id, 'dismiss', m) }), m)));
    }
    if (t.mask) {
      const m = el('span', { className: 'muted' }); const [x, y, ww, hh] = t.mask.rect;
      const where = (y + hh / 2 < .4 ? 'en haut ' : y + hh / 2 > .6 ? 'en bas ' : 'au milieu ') + (x + ww / 2 < .4 ? 'à gauche' : x + ww / 2 > .6 ? 'à droite' : 'au centre');
      box.append(el('div', { className: 'card', style: 'margin:.4rem 0' }, el('div', null, el('b', null, 'Zone suspecte : '), t.mask.share + ' % des fausses alertes (' + t.mask.count + ' sur ' + t.mask.total + ') viennent de la même zone, ' + where + ' de l\'image (arbre, drapeau, projecteur ?).'),
        el('div', { className: 'row', style: 'gap:.4rem;margin-top:.4rem' }, el('button', { type: 'button', className: 'sec sm', style: 'margin:0', textContent: 'Ignorer cette zone', onclick: () => act(c.id, 'mask', m) }), m, el('span', { className: 'muted', style: 'font-size:.78rem;flex:1 1 100%' }, 'Ajoute un masque : cette zone ne déclenchera plus rien et ne sera plus envoyée à l\'IA. Vous pouvez le retirer dans Caméras › Zones et masques.'))));
    }
    if (t.locked_until && Date.parse(t.locked_until) > Date.now()) box.append(el('div', { className: 'muted', style: 'font-size:.82rem' }, 'Réglage automatique suspendu jusqu\'au ' + ago(t.locked_until) + ' (une baisse précédente faisait manquer des détections réelles).'));
    if (t.history.length) box.append(el('details', null, el('summary', { className: 'muted' }, 'Historique du réglage'), ...t.history.map((h) => el('div', { className: 'muted', style: 'font-size:.82rem' }, ago(h.at) + ' · ' + (ACTION[h.action] || h.action) + (h.from ? ' (' + h.from + ' → ' + h.to + ')' : '') + (h.by === 'user' ? ' · par vous' : ' · automatique') + (h.detail ? ' — ' + h.detail : '')))));
    return box;
  }

  function card(c) {
    const a = c.ai; const box = el('div', { className: 'card aicam' }); box.dataset.cam = c.id;
    box.appendChild(el('strong', { textContent: c.name }));
    const privacy = c.masks || c.zones ? c.masks + ' masque(s), ' + c.zones + ' zone(s) surveillée(s) : appliqués avant ' + (provider === 'local' ? 'l\'analyse.' : 'tout envoi.') : (provider === 'local' ? 'Aucun masque ni zone définis : l\'image entière est analysée (sur ce serveur). ' : 'Aucun masque ni zone définis : l\'image entière partirait. ') + 'Dessinez des masques dans l\'écran Caméras (voie publique, voisins).';
    box.appendChild(el('div', { className: c.masks || c.zones ? 'muted' : 'err', textContent: privacy, style: 'color:' + (c.masks || c.zones ? '' : '#ffb020') }));
    const on = el('input', { type: 'checkbox', checked: a.enabled, style: 'width:auto' }); on.className = 'ai-on';
    const imgs = el('select', { style: 'width:auto' }); imgs.className = 'ai-images'; [1, 2, 3].forEach((n) => imgs.appendChild(el('option', { value: n, textContent: n + ' image' + (n > 1 ? 's' : ''), selected: a.images === n })));
    const gap = el('input', { type: 'number', min: 5, max: 3600, value: a.min_interval_s, style: 'width:5.5rem' }); gap.className = 'ai-gap';
    const sup = el('input', { type: 'checkbox', checked: a.suppress_none, style: 'width:auto' }); sup.className = 'ai-sup';
    const ack = el('input', { type: 'checkbox', style: 'width:auto' }); ack.className = 'ai-ack';
    const mode = el('select', { style: 'width:auto' }); mode.className = 'ai-gate'; [['0', 'Immédiate : l\'alerte part tout de suite, l\'IA la précise ensuite'], ['1', 'Après analyse : l\'alerte attend l\'IA et n\'est envoyée que si elle reconnaît quelque chose']].forEach(([v, t]) => mode.appendChild(el('option', { value: v, textContent: t, selected: (a.gate ? '1' : '0') === v })));
    const wait = el('input', { type: 'number', min: 5, max: 60, value: a.gate_wait_s, style: 'width:4.5rem' }); wait.className = 'ai-wait';
    const tune = el('select', { style: 'width:auto' }); tune.className = 'ai-tune'; [['off', 'Désactivé'], ['suggest', 'Je propose, vous décidez'], ['auto', 'Automatique (un cran à la fois, avec garde-fous)']].forEach(([v, t]) => tune.appendChild(el('option', { value: v, textContent: t, selected: a.tune === v })));
    box.append(
      el('label', { style: 'display:flex;gap:.5rem;align-items:center;font-weight:400' }, on, 'Analyser les mouvements de cette caméra avec l\'IA'),
      el('div', { className: 'row', style: 'gap:.5rem;align-items:center;margin:.3rem 0' }, 'Par événement :', imgs, 'au plus une analyse toutes les', gap, 's'),
      el('div', { style: 'margin:.5rem 0 .2rem;font-weight:600' }, 'Alerte'), el('div', { className: 'row', style: 'gap:.5rem;align-items:center' }, mode, 'attente maximale', wait, 's'),
      el('div', { className: 'muted', style: 'font-size:.8rem;margin:.2rem 0' }, 'Si l\'IA est en panne, trop lente ou sans crédit, l\'alerte part quand même : une défaillance de l\'IA ne fait jamais perdre une alerte.'),
      el('label', { style: 'display:flex;gap:.5rem;align-items:center;font-weight:400' }, sup, 'En mode immédiat : ne pas notifier quand l\'IA ne reconnaît ni personne, ni véhicule, ni animal, ni colis'),
      el('div', { style: 'margin:.7rem 0 .2rem;font-weight:600' }, 'Réglage du seuil de détection'), el('div', { className: 'row', style: 'gap:.5rem;align-items:center' }, tune),
      tuneBox(c),
    );
    if (provider === 'local') box.appendChild(el('div', { className: 'muted', textContent: a.enabled ? 'Activée : analyse locale, rien n\'est envoyé à un tiers.' : 'Analyse locale : rien n\'est envoyé à un tiers, aucune case à cocher.' }));
    else if (!a.enabled || !a.ack_at) box.appendChild(el('label', { style: 'display:flex;gap:.5rem;align-items:flex-start;font-weight:400;border:1px solid #d9a21b;border-radius:.4rem;padding:.4rem' }, ack, 'Je comprends que, pour cette caméra, des images prises lors des mouvements seront envoyées à un service tiers (1min.ai et son modèle d\'IA), et que je dois en informer les personnes concernées.'));
    else box.appendChild(el('div', { className: 'muted', textContent: 'Activée' + (a.ack_by ? ' par ' + a.ack_by : '') + (a.ack_at ? ' le ' + a.ack_at.slice(0, 10) : '') + '.' }));
    const msg = el('span', { className: 'muted', ariaLive: 'polite' });
    const save = el('button', { type: 'button', className: 'sm js-save', textContent: 'Enregistrer' });
    save.addEventListener('click', async () => {
      const r = await post('/admin/ia/cameras/' + c.id, { enabled: on.checked, images: Number(imgs.value), min_interval_s: Number(gap.value), suppress_none: sup.checked, acknowledge: ack.checked, gate: mode.value === '1', gate_wait_s: Number(wait.value), tune: tune.value });
      if (r.status === 200) { msg.textContent = 'Enregistré.'; a.enabled = on.checked; a.ack_at = r.data.ack_at || a.ack_at; a.ack_by = a.ack_by || 'vous'; if (on.checked && ack.checked && ack.parentElement) ack.parentElement.replaceWith(el('div', { className: 'muted', textContent: 'Activée.' })); }
      else msg.textContent = r.data.message || Object.values(r.data.errors || {}).flat().join(' ') || 'Refusé.';
    });
    box.append(el('div', { className: 'row', style: 'gap:.3rem;align-items:center;margin-top:.4rem' }, save, msg));
    return box;
  }
  $('a_cams').replaceChildren(...cameras.map(card));
  if (!cameras.length) $('a_cams').appendChild(el('p', { className: 'muted', textContent: 'Aucune caméra.' }));
})();
