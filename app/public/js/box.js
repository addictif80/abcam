'use strict';
/* Cadre rouge autour du mouvement détecté (coordonnées normalisées [x, y, largeur, hauteur], seulement quand la position est fiable). Superposé : l'image d'origine n'est jamais modifiée. */
window.NvrBox = {
  svg(bbox, label) {
    const NS = 'http://www.w3.org/2000/svg';
    const ok = Array.isArray(bbox) && bbox.length === 4 && bbox.every((v) => typeof v === 'number' && v >= 0 && v <= 1) && bbox[2] > 0 && bbox[3] > 0 && bbox[0] + bbox[2] <= 1.001 && bbox[1] + bbox[3] <= 1.001;
    if (!ok) return null;
    const s = document.createElementNS(NS, 'svg'); s.setAttribute('class', 'bx'); s.setAttribute('viewBox', '0 0 1 1'); s.setAttribute('preserveAspectRatio', 'none'); s.setAttribute('aria-hidden', 'true');
    const r = document.createElementNS(NS, 'rect'); [['x', bbox[0]], ['y', bbox[1]], ['width', bbox[2]], ['height', bbox[3]]].forEach(([k, v]) => r.setAttribute(k, v));
    s.append(r); if (label) s.setAttribute('aria-label', label); return s;
  },
  /** Enveloppe `img` dans un conteneur relatif et y superpose le cadre ; renvoie le conteneur. */
  wrap(img, bbox) {
    const w = document.createElement('div'); w.className = 'bxwrap'; img.replaceWith(w); w.append(img);
    const s = this.svg(bbox); if (s) w.append(s); return w;
  },
};
