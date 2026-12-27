'use strict';
/* Coque : feuille « Plus » du mobile / PWA (ouverture, fermeture au toucher hors panneau, Échap). */
(function () {
  const btn = document.getElementById('moreBtn'), sheet = document.getElementById('moreSheet');
  if (!btn || !sheet) return;
  const close = () => { sheet.hidden = true; btn.focus({ preventScroll: true }); };
  btn.addEventListener('click', () => { sheet.hidden = false; sheet.querySelector('a').focus({ preventScroll: true }); });
  sheet.addEventListener('click', (e) => { if (e.target === sheet) close(); });
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !sheet.hidden) close(); });
})();
