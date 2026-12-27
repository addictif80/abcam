// Statistiques : « ville » de détections — une colonne par (jour de la semaine × heure), hauteur et couleur selon le nombre d'événements.
// Glisser pour tourner, survol / toucher pour lire une colonne. Cumuls seulement : aucune image.
import * as THREE from 'three';
import { createStage, labelSprite } from './_stage.js';

const DAYS = ['Lun', 'Mar', 'Mer', 'Jeu', 'Ven', 'Sam', 'Dim'];
const STOPS = ['#33407a', '#5b7bff', '#5fe3d0', '#f5b94e', '#ff7a59'].map((c) => new THREE.Color(c));
const ramp = (t) => { const x = Math.min(1, Math.max(0, t)) * (STOPS.length - 1); const i = Math.min(STOPS.length - 2, Math.floor(x)); return STOPS[i].clone().lerp(STOPS[i + 1], x - i); };

export function mountHeat(canvas, host, onTip) {
  const view = { az: -0.35, el: 0.72, tAz: -0.35, tEl: 0.72, dist: 21 };
  const cells = []; let counts = new Array(168).fill(0), shown = new Array(168).fill(0), max = 1, hover = -1, down = null;
  const st = createStage({ canvas, host, fov: 38, near: 0.1, far: 120, dprMax: 1.75,
    update(t, dt, s) {
      view.az += (view.tAz - view.az) * Math.min(1, dt * 6); view.el += (view.tEl - view.el) * Math.min(1, dt * 6);
      if (!down && !s.still) view.tAz += Math.sin(t * .2) * dt * .03;
      const d = view.dist; s.camera.position.set(Math.sin(view.az) * Math.cos(view.el) * d, Math.sin(view.el) * d, Math.cos(view.az) * Math.cos(view.el) * d); s.camera.lookAt(0, 0.8, 0);
      let moving = false;
      for (let i = 0; i < 168; i++) {
        const target = counts[i] > 0 ? 0.12 + 5.4 * Math.sqrt(counts[i] / max) : 0.05; const k = s.still ? 1 : Math.min(1, dt * 5);
        const h = shown[i] + (target - shown[i]) * k; if (Math.abs(h - shown[i]) > 0.002) moving = true; shown[i] = h;
        const d2 = Math.floor(i / 24), hr = i % 24; const lift = i === hover ? 1.06 : 1;
        dummy.position.set(hr - 11.5, h * lift / 2, d2 - 3); dummy.scale.set(.78, h * lift, .78); dummy.updateMatrix(); mesh.setMatrixAt(i, dummy.matrix);
      }
      mesh.instanceMatrix.needsUpdate = true; if (moving) s.dirty = true;
    },
    onResize(w, h, s) { view.dist = w / h < 0.9 ? 47 : (w / h < 1.5 ? 30 : 23); },
  });
  if (!st) return null;
  const { scene, camera } = st; const dummy = new THREE.Object3D();
  scene.fog = new THREE.Fog(0x06080b, 26, 60);
  scene.add(new THREE.HemisphereLight(0xaabcff, 0x10141c, 1.35)); const sun = new THREE.DirectionalLight(0xffffff, 1.6); sun.position.set(-8, 16, 10); scene.add(sun);
  const mesh = new THREE.InstancedMesh(new THREE.BoxGeometry(1, 1, 1), new THREE.MeshLambertMaterial({ color: 0xffffff }), 168); mesh.frustumCulled = false; scene.add(mesh);
  for (let i = 0; i < 168; i++) mesh.setColorAt(i, new THREE.Color('#33407a'));
  const base = new THREE.Mesh(new THREE.BoxGeometry(25.5, .12, 8.2), new THREE.MeshBasicMaterial({ color: 0x0d1219 })); base.position.y = -.07; scene.add(base);
  const grid = new THREE.GridHelper(26, 26, 0x2a3350, 0x161c2c); grid.scale.set(1, 1, 8 / 26); grid.position.y = 0; scene.add(grid);
  for (let h = 0; h < 24; h += 3) { const l = labelSprite(h + 'h', { size: 24 }); l.position.set(h - 11.5, .05, 4.5); l.scale.multiplyScalar(.85); scene.add(l); }
  DAYS.forEach((d, i) => { const l = labelSprite(d, { size: 24 }); l.position.set(-13.4, .05, i - 3); l.scale.multiplyScalar(.85); scene.add(l); });

  function paint() {
    max = Math.max(1, ...counts);
    for (let i = 0; i < 168; i++) mesh.setColorAt(i, counts[i] > 0 ? ramp(Math.sqrt(counts[i] / max)) : new THREE.Color('#1a2130'));
    mesh.instanceColor.needsUpdate = true; st.invalidate();
  }
  const ray = new THREE.Raycaster(); const ndc = new THREE.Vector2();
  function pick(e) {
    const r = canvas.getBoundingClientRect(); ndc.set(((e.clientX - r.left) / r.width) * 2 - 1, -((e.clientY - r.top) / r.height) * 2 + 1);
    ray.setFromCamera(ndc, camera); const hit = ray.intersectObject(mesh)[0]; const id = hit ? hit.instanceId : -1;
    if (id !== hover) { hover = id; st.invalidate(); }
    if (onTip) { if (id < 0) onTip(null); else { const p = hit.point.clone().project(camera); onTip({ day: Math.floor(id / 24), hour: id % 24, count: counts[id], x: (p.x * .5 + .5) * r.width, y: (-p.y * .5 + .5) * r.height }); } }
  }
  canvas.addEventListener('pointerdown', (e) => { down = { x: e.clientX, y: e.clientY, az: view.tAz, el: view.tEl, moved: false }; canvas.setPointerCapture(e.pointerId); });
  canvas.addEventListener('pointermove', (e) => {
    if (down) { const dx = e.clientX - down.x, dy = e.clientY - down.y; if (Math.abs(dx) + Math.abs(dy) > 5) down.moved = true;
      view.tAz = Math.max(-1.2, Math.min(1.2, down.az - dx * .006)); view.tEl = Math.max(.22, Math.min(1.25, down.el + dy * .005)); st.invalidate(); }
    else if (e.pointerType === 'mouse') pick(e);
  });
  canvas.addEventListener('pointerup', (e) => { if (down && !down.moved) pick(e); down = null; });
  canvas.addEventListener('pointerleave', () => { if (!down) { hover = -1; if (onTip) onTip(null); st.invalidate(); } });
  canvas.addEventListener('wheel', (e) => { if (e.ctrlKey || e.metaKey) { e.preventDefault(); view.dist = Math.max(14, Math.min(40, view.dist + e.deltaY * .02)); st.invalidate(); } }, { passive: false });
  st.start();
  return { set(heat) { counts = heat.flat(); paint(); }, dispose() { st.dispose(); } };
}
