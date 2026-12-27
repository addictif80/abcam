// Vue d'ensemble : un plan 3D du site avec les caméras, leur champ de vision et une onde colorée à chaque détection.
// Glisser = tourner, molette / pincer = zoom, toucher une caméra = détails. En mode placement (administrateurs) : glisser une caméra la déplace.
import * as THREE from 'three';
import { createStage, labelSprite } from './_stage.js';

const GW = 20, GD = 13;                         // taille du terrain (unités)
const SX = 8.6, SZ = 5.4;                       // x, z normalisés [-1, 1] → monde
const TYPE_COL = { person: '#ff7a59', vehicle: '#6a8dff', animal: '#3ddc97', package: '#f5b94e', motion: '#8c97a7' };
const rnd = (seed) => () => (seed = (seed * 16807) % 2147483647) / 2147483647;

export function mountSite(canvas, host, cb = {}) {
  const view = { az: -0.5, el: 0.82, tAz: -0.5, tEl: 0.82, dist: 25, tDist: 25 };
  const cams = new Map(); const pulses = []; let selected = null, hover = null, edit = false, drag = null, idleT = 0; const ptrs = new Map(); let pinch = 0;
  const st = createStage({ canvas, host, fov: 36, near: 0.1, far: 150, dprMax: 1.75,
    update(t, dt, s) {
      const k = Math.min(1, dt * 6); view.az += (view.tAz - view.az) * k; view.el += (view.tEl - view.el) * k; view.dist += (view.tDist - view.dist) * k;
      if (!ptrs.size && !edit && !s.still) { idleT += dt; if (idleT > 4) view.tAz += Math.sin(t * .15) * dt * .02; }
      const d = view.dist; s.camera.position.set(Math.sin(view.az) * Math.cos(view.el) * d, Math.sin(view.el) * d, Math.cos(view.az) * Math.cos(view.el) * d); s.camera.lookAt(0, 0, 0.3);
      for (let i = pulses.length - 1; i >= 0; i--) { const p = pulses[i]; const a = (t - p.t0) / 2.4; if (a >= 1) { p.ring.parent.remove(p.ring); p.ring.geometry.dispose(); p.ring.material.dispose(); pulses.splice(i, 1); continue; } p.ring.scale.setScalar(.3 + a * 3.4); p.ring.material.opacity = (1 - a) * (1 - a) * .9; }
      cams.forEach((c) => {
        // Orientation : fixe (réglée par l'administrateur) ou SUIVIE en direct depuis la position PTZ réelle de la caméra, sauf pendant le placement.
        const tgt = !edit && c.ptz && c.pan0 != null && c.pan != null ? c.rot + (c.pan - c.pan0) * (c.range / 2) * (c.rev ? -1 : 1) : c.rot;
        let d = ((tgt - c.yaw + 540) % 360) - 180; if (c.yaw === undefined || !isFinite(d)) { c.yaw = tgt; d = 0; }
        c.yaw += d * Math.min(1, dt * 5); if (Math.abs(d) > .05) s.dirty = true;
        c.g.rotation.y = -THREE.MathUtils.degToRad(c.yaw); canvas.dataset['yaw' + c.id] = String(Math.round(((c.yaw % 360) + 360) % 360));
      });
      cams.forEach((c) => { const on = c.id === selected || c.id === hover; c.wedge.material.opacity += ((on ? .42 : .22) - c.wedge.material.opacity) * k; c.lens.material.color.set(c.flash > t ? '#ffffff' : (on ? '#8aa6ff' : '#6a8dff')); c.label.material.opacity = on || !edit ? 1 : .85; });
      s.dirty = s.dirty || pulses.length > 0 || Math.abs(view.az - view.tAz) > 1e-3 || Math.abs(view.el - view.tEl) > 1e-3 || Math.abs(view.dist - view.tDist) > 1e-2;
    },
    onResize(w, h, s) { const r = w / h; view.tDist = view.dist = r < 0.8 ? 42 : (r < 1.4 ? 32 : 27); },
  });
  if (!st) return null;
  const { scene, camera } = st; st.still = false;
  scene.fog = new THREE.Fog(0x06080b, 34, 70);
  scene.add(new THREE.HemisphereLight(0xb8c8ff, 0x1a2233, 2.3)); const sun = new THREE.DirectionalLight(0xffffff, 2.1); sun.position.set(-9, 16, 8); scene.add(sun);

  // Terrain
  const ground = new THREE.Mesh(new THREE.BoxGeometry(GW, .4, GD), new THREE.MeshLambertMaterial({ color: 0x18212f })); ground.position.y = -.2; scene.add(ground);
  const edge = new THREE.LineSegments(new THREE.EdgesGeometry(new THREE.BoxGeometry(GW, .4, GD)), new THREE.LineBasicMaterial({ color: 0x31407a, transparent: true, opacity: .8 })); edge.position.y = -.2; scene.add(edge);
  const grid = new THREE.GridHelper(GW, GW, 0x34406a, 0x1d2540); grid.scale.set(1, 1, GD / GW); grid.position.y = .01; grid.material.transparent = true; grid.material.opacity = .8; scene.add(grid);
  const path = new THREE.Mesh(new THREE.BoxGeometry(2.2, .04, 6.5), new THREE.MeshLambertMaterial({ color: 0x1e2838 })); path.position.set(3.6, .02, 3.6); scene.add(path);
  // Maison (volume simple) + toit + contour lumineux
  const house = new THREE.Group(); house.position.set(-2.6, 0, -1.4); scene.add(house);
  const body = new THREE.Mesh(new THREE.BoxGeometry(6.4, 2.6, 4.2), new THREE.MeshLambertMaterial({ color: 0x26324a })); body.position.y = 1.3; house.add(body);
  const roof = new THREE.Mesh(new THREE.BoxGeometry(6.9, .22, 4.7), new THREE.MeshLambertMaterial({ color: 0x303d58 })); roof.position.y = 2.72; house.add(roof);
  const hl = new THREE.LineSegments(new THREE.EdgesGeometry(body.geometry), new THREE.LineBasicMaterial({ color: 0x6a8dff, transparent: true, opacity: .55 })); hl.position.copy(body.position); house.add(hl);
  for (let i = 0; i < 3; i++) { const w = new THREE.Mesh(new THREE.BoxGeometry(.9, .9, .06), new THREE.MeshBasicMaterial({ color: 0x5fe3d0, transparent: true, opacity: .35 })); w.position.set(-2 + i * 2, 1.45, 2.12); house.add(w); }
  // Végétation en volumes simples
  const R = rnd(7); const treeMat = new THREE.MeshLambertMaterial({ color: 0x17332f }), trunkMat = new THREE.MeshLambertMaterial({ color: 0x1b2230 });
  [[-8.2, 4.8], [-6.6, 5.4], [7.8, -4.6], [8.4, 3], [-8.6, -4.8], [6.2, -5.4], [-1.5, 5.3], [0.8, -5.5], [8.8, -1.2]].forEach(([x, z]) => {
    const g = new THREE.Group(); const h = .9 + R() * .9; const trunk = new THREE.Mesh(new THREE.CylinderGeometry(.08, .12, .6, 6), trunkMat); trunk.position.y = .3; g.add(trunk);
    const crown = new THREE.Mesh(new THREE.ConeGeometry(.5 + R() * .3, h + .8, 7), treeMat); crown.position.y = .6 + (h + .8) / 2; g.add(crown); g.position.set(x, 0, z); scene.add(g);
  });

  function makeCam(c) {
    const g = new THREE.Group(); g.scale.setScalar(1.45); const pole = new THREE.Mesh(new THREE.CylinderGeometry(.04, .05, 1.5, 8), new THREE.MeshLambertMaterial({ color: 0x3b475c })); pole.position.y = .75; g.add(pole);
    const head = new THREE.Group(); head.position.y = 1.55; g.add(head);
    const body = new THREE.Mesh(new THREE.BoxGeometry(.34, .24, .46), new THREE.MeshLambertMaterial({ color: 0xdfe6f2 })); head.add(body);
    const lens = new THREE.Mesh(new THREE.CylinderGeometry(.1, .1, .08, 20), new THREE.MeshBasicMaterial({ color: 0x6a8dff })); lens.rotation.x = Math.PI / 2; lens.position.z = -.26; head.add(lens);
    const sg = new THREE.CircleGeometry(4.6, 40, Math.PI / 2 - .62, 1.24); sg.rotateX(-Math.PI / 2);
    const wedge = new THREE.Mesh(sg, new THREE.MeshBasicMaterial({ color: 0x6a8dff, transparent: true, opacity: .22, depthWrite: false, side: THREE.DoubleSide, blending: THREE.AdditiveBlending })); wedge.position.y = .03; g.add(wedge);
    const hit = new THREE.Mesh(new THREE.SphereGeometry(.85, 10, 8), new THREE.MeshBasicMaterial({ visible: false })); hit.position.y = 1.1; hit.userData.camId = c.id; g.add(hit);
    const label = labelSprite(c.name); label.position.set(0, 2.5, 0); label.scale.multiplyScalar(1.5); g.add(label);
    scene.add(g); const o = { id: c.id, g, head, lens, wedge, hit, label, flash: 0, name: c.name }; return o;
  }
  function place(o, c) { o.g.position.set(c.x * SX, 0, c.z * SZ); o.x = c.x; o.z = c.z; o.rot = c.rot; o.ptz = !!c.ptz; o.pan0 = c.pan0 == null ? null : c.pan0; o.range = c.range || 360; o.rev = !!c.rev; if (o.yaw === undefined) { o.yaw = c.rot; o.g.rotation.y = -THREE.MathUtils.degToRad(c.rot); } }

  const api = {
    set(list) {
      const keep = new Set(list.map((c) => c.id));
      cams.forEach((o, id) => { if (!keep.has(id)) { scene.remove(o.g); cams.delete(id); } });
      list.forEach((c) => { let o = cams.get(c.id); if (!o) { o = makeCam(c); cams.set(c.id, o); } if (o.name !== c.name) { o.g.remove(o.label); o.label = labelSprite(c.name); o.label.position.set(0, 2.5, 0); o.label.scale.multiplyScalar(1.5); o.g.add(o.label); o.name = c.name; } if (!(drag && drag.o === o)) place(o, c); });
      st.invalidate();
    },
    pulse(id, type) {
      const o = cams.get(id); if (!o) return; const rg = new THREE.RingGeometry(.9, 1, 64); rg.rotateX(-Math.PI / 2);
      const ring = new THREE.Mesh(rg, new THREE.MeshBasicMaterial({ color: TYPE_COL[type] || TYPE_COL.motion, transparent: true, opacity: .9, depthWrite: false, blending: THREE.AdditiveBlending })); ring.position.y = .05; o.g.add(ring);
      pulses.push({ ring, t0: st.t }); o.flash = st.t + .6; st.invalidate();
    },
    select(id) { selected = id; st.invalidate(); },
    setEdit(v) { edit = v; canvas.style.touchAction = v ? 'none' : 'pan-y'; if (v) { view.tEl = 1.35; view.tAz = 0; } st.invalidate(); },
    topdown(v) { view.tEl = v ? 1.4 : .82; if (v) view.tAz = 0; st.invalidate(); },
    rotate(id, deg) { const o = cams.get(id); if (!o) return; o.rot = ((deg % 360) + 360) % 360; st.invalidate(); },
    setPositions(map) { cams.forEach((o, id) => { const p = map && map[id]; o.pan = p ? p.pan : null; }); st.invalidate(); },
    get(id) { const o = cams.get(id); return o ? { x: o.x, z: o.z, rot: o.rot, pan: o.pan == null ? null : o.pan } : null; },
    dispose() { st.dispose(); },
  };

  // Interaction
  const ray = new THREE.Raycaster(); const ndc = new THREE.Vector2(); const plane = new THREE.Plane(new THREE.Vector3(0, 1, 0), 0); const hitPt = new THREE.Vector3();
  const setNdc = (e) => { const r = canvas.getBoundingClientRect(); ndc.set(((e.clientX - r.left) / r.width) * 2 - 1, -((e.clientY - r.top) / r.height) * 2 + 1); ray.setFromCamera(ndc, camera); };
  const pickCam = (e) => { setNdc(e); const hit = ray.intersectObjects([...cams.values()].map((o) => o.hit))[0]; return hit ? hit.object.userData.camId : null; };
  canvas.addEventListener('pointerdown', (e) => {
    idleT = 0; ptrs.set(e.pointerId, { x: e.clientX, y: e.clientY }); canvas.setPointerCapture(e.pointerId);
    if (ptrs.size === 2) { const [a, b] = [...ptrs.values()]; pinch = Math.hypot(a.x - b.x, a.y - b.y); drag = null; return; }
    const id = pickCam(e); drag = { x: e.clientX, y: e.clientY, az: view.tAz, el: view.tEl, moved: false, id, o: edit && id != null ? cams.get(id) : null };
  });
  canvas.addEventListener('pointermove', (e) => {
    const p = ptrs.get(e.pointerId); if (p) { p.x = e.clientX; p.y = e.clientY; }
    if (ptrs.size === 2) { const [a, b] = [...ptrs.values()]; const d = Math.hypot(a.x - b.x, a.y - b.y); view.tDist = Math.max(11, Math.min(45, view.tDist * (pinch / d))); pinch = d; st.invalidate(); return; }
    if (drag) {
      const dx = e.clientX - drag.x, dy = e.clientY - drag.y; if (Math.abs(dx) + Math.abs(dy) > 5) drag.moved = true;
      if (drag.o && drag.moved) { setNdc(e); if (ray.ray.intersectPlane(plane, hitPt)) { drag.o.x = Math.max(-1, Math.min(1, hitPt.x / SX)); drag.o.z = Math.max(-1, Math.min(1, hitPt.z / SZ)); drag.o.g.position.set(drag.o.x * SX, 0, drag.o.z * SZ); } st.invalidate(); }
      else if (!drag.o) { view.tAz = Math.max(-1.5, Math.min(1.5, drag.az - dx * .006)); view.tEl = Math.max(.25, Math.min(1.45, drag.el + dy * .004)); st.invalidate(); }
    } else if (e.pointerType === 'mouse') { const id = pickCam(e); if (id !== hover) { hover = id; canvas.style.cursor = id != null ? 'pointer' : 'grab'; st.invalidate(); } }
  });
  const up = (e) => {
    ptrs.delete(e.pointerId);
    if (drag && e.pointerId !== undefined) {
      if (drag.o && drag.moved && cb.onMove) cb.onMove(drag.id, { x: +drag.o.x.toFixed(3), z: +drag.o.z.toFixed(3), rot: drag.o.rot });
      else if (!drag.moved) { const id = drag.id; selected = id; st.invalidate(); if (cb.onSelect) cb.onSelect(id); }
    }
    drag = null; pinch = 0;
  };
  canvas.addEventListener('pointerup', up); canvas.addEventListener('pointercancel', up);
  canvas.addEventListener('wheel', (e) => { if (e.ctrlKey || e.metaKey || edit) { e.preventDefault(); view.tDist = Math.max(11, Math.min(45, view.tDist + e.deltaY * .03)); st.invalidate(); } }, { passive: false });
  canvas.style.touchAction = 'pan-y'; canvas.style.cursor = 'grab';
  st.start();
  return api;
}
