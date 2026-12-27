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
  const settings = () => ({ enabled: $('a_enabled').checked, model: $('a_model').value.trim(), daily_quota: Number($('a_quota').value || 0), api_key: $('a_key').value.trim() || null });

  $('a_save').addEventListener('click', async () => {
    const r = await post('/admin/ia/reglages', settings());
    if (r.status === 200) { show($('a_msg'), true, 'Réglages enregistrés.'); $('a_key').value = ''; }
    else show($('a_msg'), false, r.data.message || Object.values(r.data.errors || {}).flat().join(' ') || 'Refusé.');
  });
  $('a_test').addEventListener('click', async () => {
    $('a_msg').textContent = 'Test en cours…';
    const s = settings(); const r = await post('/admin/ia/test', { model: s.model, api_key: s.api_key });
    if (r.status === 422) show($('a_msg'), false, 'Modèle invalide.');
    else if (r.data.ok) show($('a_msg'), true, 'Connexion à 1min.ai réussie (' + r.data.model + ', ' + r.data.latency_ms + ' ms)' + (r.data.credit_limit ? ' · crédits ' + r.data.credit_used + ' / ' + r.data.credit_limit : '') + '. Aucune image envoyée pour ce test.');
    else show($('a_msg'), false, r.data.message || 'Échec.');
  });

  function card(c) {
    const a = c.ai; const box = el('div', { className: 'card aicam' }); box.dataset.cam = c.id;
    box.appendChild(el('strong', { textContent: c.name }));
    const privacy = c.masks || c.zones ? c.masks + ' masque(s), ' + c.zones + ' zone(s) surveillée(s) : appliqués avant tout envoi.' : 'Aucun masque ni zone définis : l\'image entière partirait. Dessinez des masques dans l\'écran Caméras (voie publique, voisins).';
    box.appendChild(el('div', { className: c.masks || c.zones ? 'muted' : 'err', textContent: privacy, style: 'color:' + (c.masks || c.zones ? '' : '#ffb020') }));
    const on = el('input', { type: 'checkbox', checked: a.enabled, style: 'width:auto' }); on.className = 'ai-on';
    const imgs = el('select', { style: 'width:auto' }); imgs.className = 'ai-images'; [1, 2, 3].forEach((n) => imgs.appendChild(el('option', { value: n, textContent: n + ' image' + (n > 1 ? 's' : ''), selected: a.images === n })));
    const gap = el('input', { type: 'number', min: 5, max: 3600, value: a.min_interval_s, style: 'width:5.5rem' }); gap.className = 'ai-gap';
    const sup = el('input', { type: 'checkbox', checked: a.suppress_none, style: 'width:auto' }); sup.className = 'ai-sup';
    const ack = el('input', { type: 'checkbox', style: 'width:auto' }); ack.className = 'ai-ack';
    box.append(
      el('label', { style: 'display:flex;gap:.5rem;align-items:center;font-weight:400' }, on, 'Analyser les mouvements de cette caméra avec l\'IA'),
      el('div', { className: 'row', style: 'gap:.5rem;align-items:center;margin:.3rem 0' }, 'Par événement :', imgs, 'au plus une analyse toutes les', gap, 's'),
      el('label', { style: 'display:flex;gap:.5rem;align-items:center;font-weight:400' }, sup, 'Ne pas notifier quand l\'IA ne reconnaît ni personne, ni véhicule, ni animal, ni colis (probable fausse alerte)'),
    );
    if (!a.enabled) box.appendChild(el('label', { style: 'display:flex;gap:.5rem;align-items:flex-start;font-weight:400;border:1px solid #d9a21b;border-radius:.4rem;padding:.4rem' }, ack, 'Je comprends que, pour cette caméra, des images prises lors des mouvements seront envoyées à un service tiers (1min.ai et son modèle d\'IA), et que je dois en informer les personnes concernées.'));
    else box.appendChild(el('div', { className: 'muted', textContent: 'Activée' + (a.ack_by ? ' par ' + a.ack_by : '') + (a.ack_at ? ' le ' + a.ack_at.slice(0, 10) : '') + '.' }));
    const msg = el('span', { className: 'muted', ariaLive: 'polite' });
    const save = el('button', { type: 'button', className: 'sm js-save', textContent: 'Enregistrer' });
    save.addEventListener('click', async () => {
      const r = await post('/admin/ia/cameras/' + c.id, { enabled: on.checked, images: Number(imgs.value), min_interval_s: Number(gap.value), suppress_none: sup.checked, acknowledge: ack.checked });
      if (r.status === 200) { msg.textContent = 'Enregistré.'; a.enabled = on.checked; a.ack_at = r.data.ack_at; a.ack_by = a.ack_by || 'vous'; if (on.checked && ack.checked && ack.parentElement) ack.parentElement.replaceWith(el('div', { className: 'muted', textContent: 'Activée.' })); }
      else msg.textContent = r.data.message || Object.values(r.data.errors || {}).flat().join(' ') || 'Refusé.';
    });
    box.append(el('div', { className: 'row', style: 'gap:.3rem;align-items:center;margin-top:.4rem' }, save, msg));
    return box;
  }
  $('a_cams').replaceChildren(...cameras.map(card));
  if (!cameras.length) $('a_cams').appendChild(el('p', { className: 'muted', textContent: 'Aucune caméra.' }));
})();
