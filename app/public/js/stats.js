'use strict';
/* Statistiques : graphiques en SVG (sans bibliothèque), carte de chaleur 3D chargée à la demande. Tout texte vient de textContent. */
(function () {
  const root = document.getElementById('stats'); if (!root) return;
  const $ = (id) => document.getElementById(id);
  const NS = 'http://www.w3.org/2000/svg';
  const TYPES = [['person', 'Personnes', '#ff7a59'], ['vehicle', 'Véhicules', '#6a8dff'], ['animal', 'Animaux', '#3ddc97'], ['package', 'Colis', '#f5b94e'], ['motion', 'Mouvements', '#8c97a7']];
  const nf = new Intl.NumberFormat('fr-FR'); const rtf = new Intl.RelativeTimeFormat('fr', { numeric: 'auto' });
  let range = '7j', tab = 'det', data = null, heat = null, seq = 0;
  const h = (tag, props, ...kids) => { const e = document.createElement(tag); if (props) for (const [k, v] of Object.entries(props)) { if (k === 'class') e.className = v; else if (k === 'style') e.style.cssText = v; else e[k] = v; } kids.flat().forEach((c) => e.append(c)); return e; };
  const s = (tag, attrs, ...kids) => { const e = document.createElementNS(NS, tag); for (const [k, v] of Object.entries(attrs || {})) e.setAttribute(k, v); kids.forEach((c) => e.append(c)); return e; };
  const dur = (sec) => { if (!sec) return '0 min'; const m = Math.round(sec / 60); return m >= 60 ? Math.floor(m / 60) + ' h ' + String(m % 60).padStart(2, '0') : Math.max(1, m) + ' min'; };
  const mins = (m) => (m >= 60 ? Math.floor(m / 60) + ' h ' + String(m % 60).padStart(2, '0') : m + ' min');
  const rel = (iso) => { if (!iso) return 'jamais'; const d = (Date.parse(iso) - Date.now()) / 1000; const a = Math.abs(d); if (a < 90) return "à l'instant"; if (a < 3600) return rtf.format(Math.round(d / 60), 'minute'); if (a < 86400) return rtf.format(Math.round(d / 3600), 'hour'); return rtf.format(Math.round(d / 86400), 'day'); };

  function delta(cur, prev, inverse) {
    if (!prev && !cur) return h('div', { class: 'd' }, 'aucune activité'); if (!prev) return h('div', { class: 'd' }, 'nouveau');
    const p = Math.round(((cur - prev) / prev) * 100); const up = p > 0;
    return h('div', { class: 'd ' + (p === 0 ? '' : (up !== !!inverse ? 'up' : 'down')) }, (p > 0 ? '▲ +' : p < 0 ? '▼ ' : '= ') + p + ' % vs période précédente');
  }
  function spark(vals, color) {
    const w = 120, ht = 34, max = Math.max(1, ...vals); const step = vals.length > 1 ? w / (vals.length - 1) : w;
    const pts = vals.map((v, i) => [i * step, ht - 3 - (v / max) * (ht - 8)]);
    const d = pts.map((p, i) => (i ? 'L' : 'M') + p[0].toFixed(1) + ' ' + p[1].toFixed(1)).join(' ');
    return s('svg', { class: 'spark', viewBox: `0 0 ${w} ${ht}`, preserveAspectRatio: 'none', 'aria-hidden': 'true' }, s('path', { d: d + ` L${w} ${ht} L0 ${ht} Z`, fill: color, opacity: '.12' }), s('path', { d, fill: 'none', stroke: color, 'stroke-width': '1.8', 'stroke-linejoin': 'round', 'stroke-linecap': 'round' }));
  }
  const kpi = (k, v, d, sp) => h('div', { class: 'kpi' }, h('div', { class: 'k' }, k), h('div', { class: 'v' }, v), d || h('div', { class: 'd' }), sp || '');

  // ---- Barres empilées par période -------------------------------------------------------------------------------------------------------------------------
  function stacked(box, series, keys, colors, tipText) {
    box.replaceChildren();
    const W = 820, H = 250, L = 34, B = 26, T = 10, n = series.length; const max = Math.max(1, ...series.map((x) => x.total)); const nice = niceMax(max);
    const svg = s('svg', { viewBox: `0 0 ${W} ${H}`, class: 'chart', role: 'img', 'aria-label': 'Histogramme' });
    for (let i = 0; i <= 4; i++) { const y = T + (H - T - B) * (1 - i / 4); svg.append(s('line', { x1: L, x2: W, y1: y, y2: y, stroke: 'rgba(255,255,255,.06)' })); const t = s('text', { x: L - 6, y: y + 4, 'text-anchor': 'end', fill: '#5d6878', 'font-size': '11' }); t.textContent = nf.format(Math.round(nice * i / 4)); svg.append(t); }
    const bw = (W - L) / n, gap = Math.min(10, bw * .26); const wrap = h('div', { class: 'chartwrap' }); const tip = h('div', { class: 'stat-tip', hidden: true });
    series.forEach((x, i) => {
      let y = H - B; const bx = L + i * bw + gap / 2, w = bw - gap;
      keys.forEach((k, ki) => { const v = x.by[k] || 0; if (!v) return; const hh = (H - T - B) * v / nice; y -= hh; svg.append(s('rect', { x: bx.toFixed(1), y: y.toFixed(1), width: w.toFixed(1), height: Math.max(1, hh).toFixed(1), rx: ki === keys.length - 1 || y < T + 1 ? Math.min(4, w / 2) : 0, fill: colors[ki] })); });
      const hit = s('rect', { x: L + i * bw, y: T, width: bw, height: H - T - B, fill: 'transparent' });
      hit.addEventListener('pointerenter', () => { tip.hidden = false; tip.textContent = tipText(x); tip.style.left = ((L + (i + .5) * bw) / W * 100) + '%'; tip.style.top = '6%'; });
      hit.addEventListener('pointerleave', () => { tip.hidden = true; }); svg.append(hit);
      const every = Math.ceil(n / 12); if (i % every === 0) { const t = s('text', { x: bx + w / 2, y: H - 8, 'text-anchor': 'middle', fill: '#8c97a7', 'font-size': '11' }); t.textContent = x.label; svg.append(t); }
    });
    wrap.append(svg, tip); box.append(wrap);
  }
  function niceMax(v) { if (v <= 4) return 4; const p = Math.pow(10, Math.floor(Math.log10(v))); const f = v / p; return (f <= 1 ? 1 : f <= 2 ? 2 : f <= 5 ? 5 : 10) * p; }
  function legend(box, items) { box.replaceChildren(...items.map(([c, t]) => h('span', null, h('i', { style: 'background:' + c }), t))); }

  function donut(box, lg, by) {
    const tot = TYPES.reduce((a, [k]) => a + (by[k] || 0), 0); box.replaceChildren(); const R = 62, C = 2 * Math.PI * R;
    const svg = s('svg', { viewBox: '0 0 160 160', width: '180', height: '180', role: 'img', 'aria-label': 'Répartition par type' }); svg.append(s('circle', { cx: 80, cy: 80, r: R, fill: 'none', stroke: 'rgba(255,255,255,.06)', 'stroke-width': '16' }));
    let off = 0; if (tot) TYPES.forEach(([k, , c]) => { const v = by[k] || 0; if (!v) return; const len = C * v / tot; svg.append(s('circle', { cx: 80, cy: 80, r: R, fill: 'none', stroke: c, 'stroke-width': '16', 'stroke-dasharray': `${Math.max(0, len - 2).toFixed(2)} ${C.toFixed(2)}`, 'stroke-dashoffset': (-off).toFixed(2), transform: 'rotate(-90 80 80)', 'stroke-linecap': 'butt' })); off += len; });
    const t1 = s('text', { x: 80, y: 82, 'text-anchor': 'middle', fill: '#e8ecf2', 'font-size': '26', 'font-weight': '650' }); t1.textContent = nf.format(tot); const t2 = s('text', { x: 80, y: 100, 'text-anchor': 'middle', fill: '#8c97a7', 'font-size': '10.5' }); t2.textContent = tot ? 'détections' : 'aucune détection'; svg.append(t1, t2); box.append(svg);
    lg.replaceChildren(...TYPES.filter(([k]) => by[k]).map(([k, n, c]) => h('span', null, h('i', { style: 'background:' + c }), n + ' ' + nf.format(by[k]) + (tot ? ' (' + Math.round(100 * by[k] / tot) + ' %)' : ''))));
  }
  function bars(box, items, fmt) {
    box.replaceChildren(); if (!items.length) { box.append(h('div', { class: 'empty' }, 'Aucune donnée sur la période.')); return; }
    const max = Math.max(1, ...items.map((i) => i.v));
    items.forEach((i) => box.append(h('div', { class: 'b' }, h('span', { title: i.name, style: 'overflow:hidden;text-overflow:ellipsis;white-space:nowrap' }, i.name), h('div', { class: 't' }, h('i', { style: 'width:' + (100 * i.v / max).toFixed(1) + '%;' + (i.color ? 'background:' + i.color : '') })), h('span', { class: 'n' }, fmt ? fmt(i.v) : nf.format(i.v)))));
  }
  function hours(box, by) {
    box.replaceChildren(); const W = 620, H = 150, L = 4, B = 22, max = Math.max(1, ...by); const bw = (W - L) / 24;
    const svg = s('svg', { viewBox: `0 0 ${W} ${H}`, class: 'chart', role: 'img', 'aria-label': 'Détections par heure' });
    svg.append(s('rect', { x: L, y: 0, width: bw * 6, height: H - B, fill: 'rgba(255,255,255,.025)' }), s('rect', { x: L + bw * 21, y: 0, width: bw * 3, height: H - B, fill: 'rgba(255,255,255,.025)' }));
    by.forEach((v, i) => { const hh = (H - B - 6) * v / max; svg.append(s('rect', { x: (L + i * bw + 2).toFixed(1), y: (H - B - hh).toFixed(1), width: (bw - 4).toFixed(1), height: Math.max(v ? 2 : 0, hh).toFixed(1), rx: 3, fill: v === max && v ? '#ff7a59' : '#6a8dff', opacity: v ? 1 : .25 })); if (i % 3 === 0) { const t = s('text', { x: L + i * bw + bw / 2, y: H - 6, 'text-anchor': 'middle', fill: '#8c97a7', 'font-size': '10.5' }); t.textContent = i + 'h'; svg.append(t); } });
    box.append(svg);
  }

  // ---- Détections ------------------------------------------------------------------------------------------------------------------------------------------------
  function renderDet(d) {
    const t = d.totals, by = t.by_type; const ser = d.series.map((x) => ({ ...x, total: x.events, by: x.by_type }));
    $('k_det').replaceChildren(
      kpi('Détections', nf.format(t.events), delta(t.events, t.prev_events), spark(ser.map((x) => x.events), '#6a8dff')),
      kpi('Personnes', nf.format(by.person), h('div', { class: 'd' }, t.events ? Math.round(100 * by.person / t.events) + ' % des détections' : '—')),
      kpi('Véhicules', nf.format(by.vehicle), h('div', { class: 'd' }, t.events ? Math.round(100 * by.vehicle / t.events) + ' % des détections' : '—')),
      kpi('Animaux et colis', nf.format(by.animal + by.package), h('div', { class: 'd' }, nf.format(by.animal) + ' animaux · ' + nf.format(by.package) + ' colis')),
      kpi('Temps cumulé', dur(t.duration_s), h('div', { class: 'd' }, t.conf ? 'confiance moyenne ' + t.conf + ' %' : '—')),
      t.false_rate !== null ? kpi('Fausses alertes (IA)', t.false_rate + ' %', h('div', { class: 'd' }, 'sur ' + nf.format(t.ai_done + t.ai_none) + ' événements jugés')) : kpi('Heure la plus active', d.peak_hour !== null ? d.peak_hour + ' h' : '—', h('div', { class: 'd' }, d.busiest ? 'pic : ' + d.busiest.label + ' (' + d.busiest.events + ')' : '—')),
    );
    stacked($('ch_series'), ser, TYPES.map((x) => x[0]), TYPES.map((x) => x[2]), (x) => x.label + ' : ' + nf.format(x.events) + ' détection' + (x.events > 1 ? 's' : ''));
    legend($('lg_series'), TYPES.map(([, n, c]) => [c, n]));
    donut($('ch_donut'), $('lg_donut'), by);
    bars($('by_cam'), d.by_camera.map((c) => ({ name: c.name, v: c.events })));
    hours($('ch_hours'), d.by_hour);
    const rec = [];
    rec.push(['Jour le plus chargé', d.busiest ? d.busiest.label + ' · ' + nf.format(d.busiest.events) : '—']); rec.push(['Heure de pointe', d.peak_hour !== null ? d.peak_hour + ' h – ' + (d.peak_hour + 1) + ' h' : '—']);
    rec.push(['Caméra la plus active', d.by_camera[0] ? d.by_camera[0].name + ' · ' + nf.format(d.by_camera[0].events) : '—']); rec.push(['Durée moyenne', t.events ? Math.max(1, Math.round(t.duration_s / t.events)) + ' s par détection' : '—']);
    $('records').replaceChildren(...rec.map(([k, v]) => h('div', null, h('div', { class: 'muted', style: 'font-size:.78rem;text-transform:uppercase;letter-spacing:.05em' }, k), h('div', { style: 'font-size:1.05rem;font-weight:600' }, v))));
    $('st_note').textContent = 'Les cumuls sont conservés ' + (d.since ? 'depuis le ' + new Date(d.since + 'T12:00').toLocaleDateString('fr-FR', { day: 'numeric', month: 'long', year: 'numeric' }) : '') + ' pendant 400 jours, bien au-delà des ' + d.retention_days + ' jours de rétention des images et vidéos. Seules les caméras que vous avez le droit de voir sont comptées.';
    if (heat) heat.set(d.heat);
  }

  // ---- Utilisation -----------------------------------------------------------------------------------------------------------------------------------------------
  function renderUse(d) {
    const u = d.users; if (!u) return; const k = u.kpi;
    $('k_use').replaceChildren(
      kpi('Connexions', nf.format(k.logins), delta(k.logins, k.prev_logins, true), spark(u.series.map((x) => x.ok), '#3ddc97')),
      kpi('Utilisateurs actifs', k.active_users + ' / ' + k.accounts, h('div', { class: 'd' }, nf.format(k.devices) + ' appareil' + (k.devices > 1 ? 's' : '') + ' enregistré' + (k.devices > 1 ? 's' : ''))),
      kpi('Direct', mins(k.live_min), h('div', { class: 'd' }, 'minutes de visionnage')), kpi('Relecture', mins(k.play_min), h('div', { class: 'd' }, 'minutes de visionnage')),
      kpi('Échecs de connexion', nf.format(k.failed), h('div', { class: 'd ' + (k.failed ? 'up' : '') }, k.failed ? 'à surveiller' : 'aucun')), kpi('Accès refusés', nf.format(k.denied), h('div', { class: 'd ' + (k.denied ? 'up' : '') }, k.recovery ? k.recovery + ' code(s) de récupération utilisé(s)' : 'flux interdits')),
    );
    stacked($('ch_logins'), u.series.map((x) => ({ ...x, total: x.ok + x.fail, by: { ok: x.ok, fail: x.fail } })), ['ok', 'fail'], ['#3ddc97', '#ff6b73'], (x) => x.label + ' : ' + x.ok + ' connexion(s), ' + x.fail + ' échec(s)');
    legend($('lg_logins'), [['#3ddc97', 'Connexions réussies'], ['#ff6b73', 'Échecs']]);
    bars($('by_view'), u.cameras.map((c) => ({ name: c.name, v: c.live + c.playback })), mins);
    const tb = $('tb_users'); tb.replaceChildren(h('thead', null, h('tr', null, h('th', null, 'Utilisateur'), h('th', null, 'Dernière connexion'), h('th', { class: 'num' }, 'Connexions'), h('th', { class: 'num' }, 'Direct'), h('th', { class: 'num' }, 'Relecture'), h('th', { class: 'num' }, 'Actions'), h('th', null, 'Caméra la plus vue'), h('th', { class: 'num' }, 'Appareils'))));
    const roles = { admin: 'Administrateur', user: 'Utilisateur', viewer: 'Lecture seule' };
    tb.append(h('tbody', null, ...u.list.map((x) => h('tr', null,
      h('td', null, h('div', { class: 'ucell' }, h('div', { class: 'av' }, x.login.slice(0, 2)), h('div', null, h('b', null, x.login), h('div', { class: 'muted', style: 'font-size:.76rem' }, (roles[x.role] || x.role) + (x.source === 'ldap' ? ' · annuaire' : ' · local') + (x.disabled ? ' · désactivé' : ''))))),
      h('td', { title: x.last_login ? new Date(x.last_login).toLocaleString('fr-FR') : '' }, rel(x.last_login)), h('td', { class: 'num' }, nf.format(x.logins)), h('td', { class: 'num' }, x.live_min ? mins(x.live_min) : '—'), h('td', { class: 'num' }, x.play_min ? mins(x.play_min) : '—'),
      h('td', { class: 'num' }, x.actions || '—'), h('td', null, x.top_camera || '—'), h('td', { class: 'num' }, x.devices)))));
  }
  function renderAi(d) {
    const a = d.ai; if (!a) return;
    $('k_ai').replaceChildren(kpi('Analyses envoyées', nf.format(a.requests), h('div', { class: 'd' }, nf.format(a.images) + ' image(s) chez le fournisseur')), kpi('Réussies', nf.format(a.ok + a.none), h('div', { class: 'd' }, a.avg_ms ? 'réponse moyenne ' + (a.avg_ms / 1000).toFixed(1) + ' s' : '—')),
      kpi('Échecs', nf.format(a.failed), h('div', { class: 'd ' + (a.failed ? 'up' : '') }, a.failed ? 'voir l\'écran IA' : 'aucun')), kpi('Non envoyées', nf.format(a.skipped), h('div', { class: 'd' }, 'quota, délai ou coupure')),
      kpi('Crédits', a.credit_used !== null ? nf.format(+a.credit_used) : '—', h('div', { class: 'd' }, a.credit_limit ? 'sur ' + nf.format(+a.credit_limit) : 'annoncés par 1min.ai')));
    const tot = a.ok + a.none + a.failed; const seg = [['Objet reconnu', a.ok, '#3ddc97'], ['Rien reconnu', a.none, '#8c97a7'], ['Échec', a.failed, '#ff6b73']];
    $('ai_split').replaceChildren(tot ? h('div', { style: 'display:flex;height:14px;border-radius:8px;overflow:hidden;background:var(--s3)' }, ...seg.map(([, v, c]) => h('div', { style: `width:${100 * v / tot}%;background:${c}` }))) : h('div', { class: 'empty' }, a.enabled ? 'Aucune analyse sur la période.' : "L'analyse par IA est désactivée."),
      h('div', { class: 'legend' }, ...seg.filter((x) => x[1]).map(([n, v, c]) => h('span', null, h('i', { style: 'background:' + c }), n + ' ' + nf.format(v)))));
    $('ai_note').textContent = a.quota ? 'Quota quotidien : ' + nf.format(a.quota) + ' analyses.' : 'Pas de quota quotidien.';
  }

  async function load() {
    const my = ++seq; $('st_msg').textContent = '';
    let r; try { r = await fetch('/statistiques/donnees?range=' + range, { headers: { Accept: 'application/json' }, credentials: 'same-origin' }); } catch (e) { r = null; }
    if (my !== seq) return; if (!r || !r.ok) { $('st_msg').textContent = 'Chargement impossible.'; return; }
    data = await r.json(); renderDet(data); renderUse(data); renderAi(data);
    $('st_sub').textContent = { '24h': 'Dernières 24 heures', '7j': '7 derniers jours', '30j': '30 derniers jours', '90j': '90 derniers jours' }[range] + ' · heures de ' + root.dataset.tz;
  }
  $('st_range').addEventListener('click', (e) => { const b = e.target.closest('button[data-range]'); if (!b) return; range = b.dataset.range; $('st_range').querySelectorAll('button').forEach((x) => x.setAttribute('aria-pressed', x === b ? 'true' : 'false')); load(); });
  $('st_tabs').addEventListener('click', (e) => { const b = e.target.closest('button[data-tab]'); if (!b) return; tab = b.dataset.tab; $('st_tabs').querySelectorAll('button').forEach((x) => x.setAttribute('aria-pressed', x === b ? 'true' : 'false')); ['det', 'use', 'ai'].forEach((k) => { const el = $('tab_' + k); if (el) el.hidden = k !== tab; }); });

  // Carte de chaleur 3D : chargée à la demande, repli propre sans WebGL.
  (async () => {
    const cv = $('heatcv'), tip = $('heattip');
    try {
      const m = await import('/js/scenes/heat.js?v=' + (window.__scenesV || '1'));
      heat = m.mountHeat(cv, $('heatscene'), (t) => { if (!t) { tip.hidden = true; return; } tip.hidden = false; tip.textContent = ['Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi', 'Dimanche'][t.day] + ' ' + t.hour + ' h – ' + (t.hour + 1) + ' h : ' + t.count + ' détection' + (t.count > 1 ? 's' : ''); tip.style.left = Math.max(70, Math.min($('heatscene').clientWidth - 70, t.x)) + 'px'; tip.style.top = t.y + 'px'; });
    } catch (e) { heat = null; }
    if (!heat) { cv.remove(); $('heatfb').hidden = false; } else if (data) heat.set(data.heat);
  })();
  load(); setInterval(() => { if (!document.hidden) load(); }, 120000);
})();
