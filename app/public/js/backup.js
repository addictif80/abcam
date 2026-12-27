'use strict';
/* Sauvegarde : déclenchement des actions (le service root-less nvr-backup les exécute) et rafraîchissement de l'état. */
(function () {
  const root = document.getElementById('bk'); if (!root) return;
  const csrf = document.querySelector('meta[name="csrf-token"]').content; const msg = document.getElementById('bk_msg');
  root.querySelectorAll('.js-bk').forEach((b) => b.addEventListener('click', async () => {
    if (b.dataset.action === 'run' && !confirm('Lancer une sauvegarde maintenant ? Elle tourne en priorité minimale et peut durer longtemps selon la liaison.')) return;
    msg.textContent = '…';
    const r = await fetch('/admin/sauvegarde/action', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify({ action: b.dataset.action }), credentials: 'same-origin' });
    const d = await r.json().catch(() => ({})); msg.textContent = d.message || (r.ok ? 'Demandé.' : 'Refusé.');
    if (r.ok) setTimeout(() => location.reload(), 20000);
  }));
  setInterval(() => { if (!document.hidden) fetch('/admin/sauvegarde/etat', { headers: { Accept: 'application/json' }, credentials: 'same-origin' }).then((r) => r.json()).then((j) => { const u = j.status && j.status.updated_at; if (u && root.dataset.u && root.dataset.u !== u) location.reload(); if (u) root.dataset.u = u; }).catch(() => {}); }, 30000);
})();
