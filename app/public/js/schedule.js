'use strict';
/* Éditeur du planning hebdomadaire d'enregistrement : plages (jours, début, fin, mode). Heures locales du serveur ; « 24:00 » = minuit de fin de journée. */
(function () {
  const dlg = document.getElementById('pland');
  if (!dlg) return;
  const $ = (id) => document.getElementById(id);
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const DAYS = ['L', 'M', 'M', 'J', 'V', 'S', 'D'], DAYN = ['lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi', 'dimanche'];
  let cam = null, btn = null, windows = [];

  function row(w, i) {
    const r = document.createElement('div'); r.className = 'row planrow'; r.style.cssText = 'gap:.3rem;align-items:center;margin:.3rem 0;padding:.3rem;border:1px solid var(--line);border-radius:.4rem';
    const days = document.createElement('span'); days.style.cssText = 'display:flex;gap:.15rem';
    DAYS.forEach((d, k) => {
      const b = document.createElement('button'); b.type = 'button'; b.className = 'chip'; b.style.cssText = 'padding:.2rem .5rem;min-width:2rem'; b.textContent = d; b.title = DAYN[k]; b.dataset.day = k + 1;
      b.setAttribute('aria-pressed', w.days.includes(k + 1) ? 'true' : 'false'); b.setAttribute('aria-label', DAYN[k]);
      b.addEventListener('click', () => { const on = b.getAttribute('aria-pressed') !== 'true'; b.setAttribute('aria-pressed', on ? 'true' : 'false'); w.days = on ? [...w.days, k + 1].sort() : w.days.filter((x) => x !== k + 1); });
      days.appendChild(b);
    });
    const from = document.createElement('input'); from.type = 'time'; from.className = 'plfrom'; from.value = w.from; from.style.cssText = 'width:auto;padding:.3rem'; from.setAttribute('aria-label', 'Début');
    const to = document.createElement('input'); to.type = 'time'; to.className = 'plto'; to.value = w.to === '24:00' ? '00:00' : w.to; to.style.cssText = 'width:auto;padding:.3rem'; to.setAttribute('aria-label', 'Fin');
    from.addEventListener('change', () => { w.from = from.value; }); to.addEventListener('change', () => { w.to = to.value === '00:00' ? '24:00' : to.value; });
    const mode = document.createElement('select'); mode.className = 'plmode'; mode.style.width = 'auto'; mode.setAttribute('aria-label', 'Mode');
    [['continuous', 'Continu'], ['event', 'Sur événement']].forEach(([v, t]) => { const o = document.createElement('option'); o.value = v; o.textContent = t; if (w.mode === v) o.selected = true; mode.appendChild(o); });
    mode.addEventListener('change', () => { w.mode = mode.value; });
    const del = document.createElement('button'); del.type = 'button'; del.className = 'sec sm'; del.textContent = '✕'; del.setAttribute('aria-label', 'Supprimer cette plage'); del.addEventListener('click', () => { windows.splice(i, 1); render(); });
    r.append(days, from, document.createTextNode('→'), to, mode, del);
    return r;
  }
  const render = () => { $('planrows').replaceChildren(...windows.map(row)); if (!windows.length) { const p = document.createElement('p'); p.className = 'muted'; p.textContent = 'Aucune plage : rien ne sera enregistré.'; $('planrows').appendChild(p); } };
  const clone = (w) => ({ days: [...w.days], from: w.from, to: w.to, mode: w.mode });
  $('planadd').addEventListener('click', () => { windows.push({ days: [1, 2, 3, 4, 5, 6, 7], from: '08:00', to: '18:00', mode: 'continuous' }); render(); });
  $('planall').addEventListener('click', () => { windows = [{ days: [1, 2, 3, 4, 5, 6, 7], from: '00:00', to: '24:00', mode: 'continuous' }]; render(); });
  $('planwork').addEventListener('click', () => { windows = [{ days: [1, 2, 3, 4, 5], from: '08:00', to: '18:00', mode: 'continuous' }]; render(); });
  $('plannight').addEventListener('click', () => { windows = [{ days: [1, 2, 3, 4, 5, 6, 7], from: '22:00', to: '06:00', mode: 'event' }]; render(); });
  $('planclose').addEventListener('click', () => { dlg.hidden = true; });

  $('plansave').addEventListener('click', async () => {
    for (const w of windows) {
      if (!w.days.length) { $('planmsg').textContent = 'Chaque plage doit avoir au moins un jour.'; return; }
      if (!w.from || !w.to || w.from === (w.to === '24:00' ? '00:00' : w.to)) { $('planmsg').textContent = 'Début et fin doivent être différents.'; return; }
    }
    if (!windows.length) { $('planmsg').textContent = 'Ajoutez au moins une plage (ou choisissez « Arrêté »).'; return; }
    $('planmsg').textContent = 'Enregistrement…';
    const audio = document.querySelector('.js-audio[data-id="' + cam + '"]').checked;
    const r = await fetch('/cameras/' + cam + '/enregistrement', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify({ mode: 'schedule', audio, schedule: { windows } }), credentials: 'same-origin' });
    let j = {}; try { j = await r.json(); } catch (e) { /* corps vide */ }
    if (!r.ok) { $('planmsg').textContent = j.message || 'Planning refusé.'; return; }
    btn.dataset.windows = JSON.stringify(windows);
    const sel = document.querySelector('.js-rec[data-id="' + cam + '"]'); sel.value = 'schedule'; sel.dataset.saved = 'schedule';
    document.querySelector('.js-recmsg[data-id="' + cam + '"]').textContent = 'planning enregistré';
    dlg.hidden = true;
  });
  document.querySelectorAll('.js-plan').forEach((b) => b.addEventListener('click', () => {
    btn = b; cam = b.dataset.id; windows = JSON.parse(b.dataset.windows || '[]').map(clone);
    $('planname').textContent = b.dataset.name; $('planmsg').textContent = ''; render(); dlg.hidden = false;
  }));
  window.NvrSchedule = { get state() { return { windows }; } };
})();
