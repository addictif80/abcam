'use strict';
/* Bascule Maison / Absent dans l'en-tête du direct. */
(function () {
  const box = document.getElementById('housemode');
  if (!box) return;
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const btns = { home: document.getElementById('hm_home'), away: document.getElementById('hm_away'), auto: document.getElementById('hm_auto') };
  function paint(s) {
    btns.home.setAttribute('aria-pressed', !s.auto && s.mode === 'home' ? 'true' : 'false'); btns.away.setAttribute('aria-pressed', !s.auto && s.mode === 'away' ? 'true' : 'false');
    btns.auto.setAttribute('aria-pressed', s.auto ? 'true' : 'false'); btns.auto.hidden = !s.has_schedule && !s.auto;
    box.dataset.mode = s.mode; document.getElementById('hm_state').textContent = s.mode === 'away' ? 'Absent' : 'Maison';
  }
  async function load() { const r = await fetch('/mode', { headers: { Accept: 'application/json' }, credentials: 'same-origin' }); if (r.ok) paint(await r.json()); }
  Object.entries(btns).forEach(([m, b]) => b.addEventListener('click', async () => {
    const r = await fetch('/mode', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify({ mode: m }), credentials: 'same-origin' });
    if (r.ok) paint(await r.json()); else document.getElementById('hm_state').textContent = 'Refusé';
  }));
  load(); setInterval(() => { if (!document.hidden) load(); }, 30000);       // un changement automatique (planning) apparaît sans recharger
})();
