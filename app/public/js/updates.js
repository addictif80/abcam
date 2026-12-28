'use strict';
/* Mises à jour : état lu auprès du service root (nvr-update), demande déposée par le panneau. Tout texte venu du serveur est inséré avec textContent. */
(function () {
  const root = document.getElementById('upd'); if (!root) return;
  const csrf = document.querySelector('meta[name="csrf-token"]').content; const tz = root.dataset.tz || 'Europe/Paris';
  const $ = (id) => document.getElementById(id);
  const el = (tag, props, ...kids) => { const e = document.createElement(tag); Object.assign(e, props || {}); kids.forEach((k) => e.append(k)); return e; };
  const fmt = (iso) => iso ? new Date(iso).toLocaleString('fr-FR', { timeZone: tz, day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—';
  const call = async (method, url, body) => {
    const r = await fetch(url, { method, headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: body ? JSON.stringify(body) : undefined, credentials: 'same-origin' });
    const j = await r.json().catch(() => ({})); return { ok: r.ok, status: r.status, j };
  };
  const err = (r) => (r.j && (r.j.message || (r.j.errors && Object.values(r.j.errors)[0][0]))) || (r.status === 403 ? 'Reconnectez-vous (connexion récente exigée).' : r.status === 429 ? 'Trop d\'essais : patientez.' : 'Refusé.');
  let last = null, wasRunning = false, failures = 0;

  function paint(d) {
    const st = d.status || {}, cur = st.current || {}, run = st.run || {};
    const running = st.state === 'running' || d.pending;
    // bandeau de résultat
    const banner = $('upd_banner'); banner.replaceChildren();
    const res = run.result;
    if (!running && res) {
      const map = { success: ['rgba(61,220,151,.4)', '✔ Mise à jour ' + (run.version || '') + ' terminée.'], rolled_back: ['var(--warn)', '↩ La mise à jour ' + (run.version || '') + ' a échoué : retour automatique à la version précédente effectué.'],
        failed: ['var(--bad)', '✘ La mise à jour ' + (run.version || '') + ' a échoué ET le retour arrière aussi : intervention manuelle nécessaire.'], refused: ['var(--warn)', 'Mise à jour refusée, rien n\'a été modifié.'] };
      const m = map[res];
      if (m) banner.append(el('div', { className: 'card', style: 'border-color:' + m[0], role: res === 'success' ? 'status' : 'alert' }, el('b', { textContent: m[1] }), run.error ? el('div', { className: 'muted', style: 'margin-top:.3rem;font-size:.88rem', textContent: run.error }) : ''));
    }
    if (st.last_error && !running) banner.append(el('div', { className: 'card', style: 'border-color:var(--warn)' }, el('b', { textContent: 'Dernière demande refusée : ' }), document.createTextNode(st.last_error.message)));
    if (d.stale && !running) banner.append(el('div', { className: 'muted', style: 'margin:.3rem 0', textContent: 'La dernière vérification date de plus de 48 h (ou n\'a jamais eu lieu).' }));
    // version installée
    const c = $('upd_current'); c.replaceChildren();
    const label = cur.tag || (cur.branch ? 'branche « ' + cur.branch + ' »' : (cur.sha ? 'commit ' + cur.sha.slice(0, 10) : 'inconnue'));
    c.append(el('div', { className: 'row', style: 'gap:.6rem;align-items:center;flex-wrap:wrap' }, el('div', {}, el('div', { className: 'muted', textContent: 'Version installée', style: 'font-size:.8rem' }), el('div', { style: 'font-size:1.4rem;font-weight:600', textContent: label })),
      el('div', { className: 'muted', style: 'font-size:.85rem', textContent: cur.sha ? 'commit ' + cur.sha.slice(0, 10) : '' })));
    if (!cur.tag && cur.sha) c.append(el('p', { className: 'muted', style: 'margin:.5rem 0 0;font-size:.85rem', textContent: 'Cette installation suit une branche (développement) : les versions taguées ne sont proposées que si elles contiennent ce code. Pour suivre les versions, installez avec NVR_REF=vX.Y.Z.' }));
    if (cur.dirty) c.append(el('p', { className: 'err', style: 'margin:.5rem 0 0', textContent: 'Le dépôt contient des modifications locales : les mises à jour sont refusées tant qu\'elles ne sont pas annulées.' }));
    const chk = el('div', { className: 'row', style: 'gap:.6rem;margin-top:.7rem;align-items:center' }); const bc = el('button', { type: 'button', className: 'sec sm', textContent: 'Vérifier maintenant', style: 'margin:0', disabled: running });
    bc.addEventListener('click', async () => { bc.disabled = true; const r = await call('POST', '/admin/mises-a-jour/verifier'); if (!r.ok) alert(err(r)); setTimeout(load, 2500); });
    chk.append(bc, el('span', { className: 'muted', style: 'font-size:.82rem', textContent: 'Dernière vérification : ' + fmt(st.checked_at) + (st.check_error ? ' (dépôt injoignable : ' + st.check_error + ')' : '') })); c.append(chk);
    // version disponible
    const a = $('upd_avail'); a.replaceChildren();
    if (st.available && !running) {
      const v = st.available;
      const card = el('div', { className: 'card', style: 'border-color:var(--accent,#5ea0ff)' }, el('h2', { style: 'margin:0 0 .3rem', textContent: 'Version ' + v.version + ' disponible' }));
      if (v.signed === true) card.append(el('p', { className: 'muted', style: 'margin:0 0 .4rem;font-size:.85rem', textContent: '✔ Étiquette signée par une clé autorisée.' }));
      if (v.notes) card.append(el('pre', { style: 'white-space:pre-wrap;margin:.4rem 0', textContent: v.notes }));
      if (v.commits && v.commits.length) { const ul = el('ul', { style: 'margin:.3rem 0 .6rem 1.1rem;padding:0;font-size:.88rem' }); v.commits.slice(0, 20).forEach((t) => ul.append(el('li', { textContent: t }))); card.append(el('div', { className: 'muted', textContent: 'Modifications :' }), ul); }
      card.append(el('p', { className: 'muted', style: 'font-size:.85rem', textContent: 'Déroulement : copie de la base de données → installation (paquets, dépendances, migrations) → redémarrage des services → test de santé. Au moindre échec, retour automatique à la version actuelle. L\'enregistrement est interrompu quelques instants.' }));
      const go = el('button', { type: 'button', textContent: 'Mettre à jour vers ' + v.version, style: 'margin:0', disabled: !!cur.dirty });
      go.addEventListener('click', async () => {
        if (!confirm('Mettre à jour vers ' + v.version + ' ?\n\nUne copie de la base est faite d\'abord ; en cas d\'échec le retour est automatique. Le site et l\'enregistrement sont brièvement interrompus.')) return;
        go.disabled = true; const r = await call('POST', '/admin/mises-a-jour/appliquer', { version: v.version, confirm: true });
        if (!r.ok) { alert(err(r)); go.disabled = false; return; }
        wasRunning = true; setTimeout(load, 1500);
      });
      card.append(go); a.append(card);
    } else if (!running && st.checked_at) a.append(el('div', { className: 'card' }, el('b', { style: 'color:var(--ok)', textContent: 'Vous êtes à jour.' })));
    // en cours
    $('upd_run').hidden = !running;
    if (running) { $('upd_step').textContent = (run.version ? 'Vers ' + run.version + ' — ' : '') + (d.pending && !run.step ? 'demande envoyée, en attente du service…' : (run.step || 'préparation')); $('upd_log').textContent = d.log || ''; $('upd_log').scrollTop = 1e6; }
    // historique
    const h = $('upd_hist'); h.replaceChildren();
    (st.history || []).forEach((x) => {
      const badge = el('span', { className: 'badge ' + (x.result === 'success' ? 'ok' : x.result === 'rolled_back' || x.result === 'refused' ? 'warn' : 'bad'), textContent: { success: 'réussie', rolled_back: 'annulée (retour arrière)', refused: 'refusée', failed: 'échec' }[x.result] || x.result });
      h.append(el('div', { style: 'padding:.4rem 0;border-bottom:1px solid var(--line,#222)' }, el('div', { className: 'row', style: 'gap:.5rem;align-items:center;flex-wrap:wrap' }, el('b', { textContent: (x.from || '?') + ' → ' + (x.version || '?') }), badge, el('span', { className: 'muted', style: 'font-size:.82rem', textContent: fmt(x.finished_at || x.started_at) })), x.error ? el('div', { className: 'muted', style: 'font-size:.85rem', textContent: x.error }) : ''));
    });
    if (!(st.history || []).length) h.append(el('div', { className: 'muted', textContent: 'Aucune mise à jour pour l\'instant.' }));
    if (wasRunning && !running) { wasRunning = false; }
    last = running;
  }

  async function load() {
    try {
      const r = await fetch('/admin/mises-a-jour/etat', { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
      if (r.status === 403 || r.status === 401) { location.reload(); return; }
      if (r.ok) { failures = 0; paint(await r.json()); schedule(); return; }
      throw new Error('http');
    } catch (e) {                                   // redémarrage de Nginx / PHP-FPM pendant la mise à jour : normal, on réessaie
      failures++; if (last) $('upd_step').textContent = 'Redémarrage des services… (reconnexion automatique)'; setTimeout(load, 3000);
    }
  }
  function schedule() { setTimeout(load, last ? 3000 : 20000); }
  load();
})();
