// Socle commun des scènes 3D : rendu à la demande, pause onglet masqué / hors écran, mouvement réduit, WebGL absent ou perdu → repli propre.
import * as THREE from 'three';


export const reduced = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;
const lowPower = () => (navigator.hardwareConcurrency || 4) <= 4 || /Android|iPhone|iPad/.test(navigator.userAgent);

export function webglOk() {
  try { const c = document.createElement('canvas'); return !!(c.getContext('webgl2') || c.getContext('webgl')); } catch (e) { return false; }
}

/** opts : { canvas, host (élément dont on suit la taille), fov, near, far, dprMax, alpha, update(t, dt, stage), onResize(w, h, stage) } */
export function createStage(opts) {
  const { canvas, host = canvas.parentElement } = opts;
  if (!webglOk()) return null;
  const renderer = new THREE.WebGLRenderer({ canvas, antialias: !lowPower(), alpha: opts.alpha !== false, powerPreference: 'low-power', preserveDrawingBuffer: false });
  renderer.setClearColor(0x000000, 0);
  const scene = new THREE.Scene();
  const camera = new THREE.PerspectiveCamera(opts.fov || 45, 1, opts.near || 0.1, opts.far || 200);
  const st = { renderer, scene, camera, w: 1, h: 1, running: false, visible: true, t: 0, raf: 0, dirty: true, still: reduced(), lost: false };
  const dprMax = opts.dprMax || (lowPower() ? 1.5 : 2);
  function resize() {
    const r = host.getBoundingClientRect(); const w = Math.max(1, Math.round(r.width)), h = Math.max(1, Math.round(r.height));
    st.w = w; st.h = h; renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, dprMax)); renderer.setSize(w, h, false);
    camera.aspect = w / h; camera.updateProjectionMatrix(); if (opts.onResize) opts.onResize(w, h, st); st.dirty = true;
  }
  new ResizeObserver(resize).observe(host); resize();
  let last = performance.now();
  function frame(now) {
    st.raf = 0; if (!st.running || st.lost) return;
    const dt = Math.min(0.05, (now - last) / 1000); last = now; st.t += dt;
    if (opts.update) opts.update(st.t, dt, st);
    renderer.render(scene, camera); st.dirty = false;
    if (!st.still || st.dirty) st.raf = requestAnimationFrame(frame);
  }
  st.start = () => { if (st.running || st.lost) return; st.running = true; last = performance.now(); if (!st.raf) st.raf = requestAnimationFrame(frame); };
  st.stop = () => { st.running = false; if (st.raf) cancelAnimationFrame(st.raf); st.raf = 0; };
  st.invalidate = () => { st.dirty = true; if (st.running && !st.raf) st.raf = requestAnimationFrame(frame); else if (!st.running && st.visible && !st.lost) { renderer.render(scene, camera); } };
  document.addEventListener('visibilitychange', () => { document.hidden ? st.stop() : (st.visible && st.start()); });
  new IntersectionObserver(([e]) => { st.visible = e.isIntersecting; (st.visible && !document.hidden) ? st.start() : st.stop(); }).observe(canvas);
  canvas.addEventListener('webglcontextlost', (e) => { e.preventDefault(); st.lost = true; st.stop(); if (opts.onLost) opts.onLost(); });
  canvas.addEventListener('webglcontextrestored', () => { st.lost = false; st.start(); });
  window.matchMedia('(prefers-reduced-motion: reduce)').addEventListener('change', (e) => { st.still = e.matches; if (!st.still) st.invalidate(); });
  st.dispose = () => { st.stop(); renderer.dispose(); };
  return st;
}

/** Texte plat (étiquettes 3D) dessiné sur un canvas 2D → sprite. */
export function labelSprite(text, { color = '#e8ecf2', bg = 'rgba(8,11,16,.78)', border = 'rgba(255,255,255,.18)', size = 30 } = {}) {
  const c = document.createElement('canvas'); const g = c.getContext('2d'); const font = `600 ${size}px Inter, system-ui, sans-serif`;
  g.font = font; const w = Math.ceil(g.measureText(text).width) + size; c.width = w; c.height = Math.round(size * 1.9);
  g.font = font; const r = c.height / 2; g.fillStyle = bg; g.strokeStyle = border; g.lineWidth = 2;
  g.beginPath(); g.roundRect(1, 1, c.width - 2, c.height - 2, r); g.fill(); g.stroke();
  g.fillStyle = color; g.textBaseline = 'middle'; g.fillText(text, size / 2, c.height / 2 + 1);
  const tex = new THREE.CanvasTexture(c); tex.colorSpace = THREE.SRGBColorSpace; tex.anisotropy = 4;
  const sp = new THREE.Sprite(new THREE.SpriteMaterial({ map: tex, transparent: true, depthWrite: false, depthTest: false }));
  sp.scale.set(c.width / c.height * 0.36, 0.36, 1); sp.renderOrder = 10; return sp;
}
