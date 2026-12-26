'use strict';
/* Mon compte : liste des appareils, révocation. */
(function () {
  const box = document.getElementById('devices');
  if (!box) return;
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const fmt = new Intl.DateTimeFormat('fr-FR', { timeZone: box.dataset.tz, dateStyle: 'short', timeStyle: 'short' });
  let devices = JSON.parse(box.dataset.devices);
  const post = (url) => fetch(url, { method: 'POST', headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' }, credentials: 'same-origin' });
  function render() {
    box.replaceChildren();
    if (!devices.length) { const p = document.createElement('p'); p.className = 'muted'; p.textContent = 'Aucun appareil enregistré.'; box.appendChild(p); return; }
    devices.forEach((d) => {
      const row = document.createElement('div'); row.className = 'card device'; row.dataset.id = d.id; row.style.cssText = 'display:flex;gap:.6rem;align-items:center;flex-wrap:wrap';
      const t = document.createElement('div'); t.style.flex = '1';
      const b = document.createElement('b'); b.textContent = d.label + (d.current ? ' (cet appareil)' : '');
      const m = document.createElement('div'); m.className = 'muted';
      m.textContent = 'Dernier usage : ' + fmt.format(new Date(d.last.replace(' ', 'T') + 'Z')) + (d.ip ? ' · ' + d.ip : '') + (d.persist ? ' · reste connecté' : '') + (d.trusted ? ' · de confiance' : '');
      t.append(b, m);
      const x = document.createElement('button'); x.type = 'button'; x.className = 'sec sm js-revoke'; x.textContent = 'Retirer';
      x.addEventListener('click', async () => { const r = await post('/compte/appareils/' + d.id + '/retirer'); if (r.ok) { devices = devices.filter((e) => e.id !== d.id); render(); document.getElementById('devmsg').textContent = 'Appareil retiré.'; } });
      row.append(t, x); box.appendChild(row);
    });
  }
  document.getElementById('revokeothers').addEventListener('click', async () => {
    const r = await post('/compte/appareils/autres/retirer');
    if (r.ok) { devices = devices.filter((d) => d.current); render(); document.getElementById('devmsg').textContent = 'Les autres appareils ont été déconnectés.'; }
  });
  render();
})();
