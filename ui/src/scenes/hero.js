// Accueil / connexion : un objectif d'optique en anneaux lumineux, un faisceau de balayage et un sol quadrillé en perspective.
// Sobre : aucun éclairage (matériaux additifs), ~200 points, ralenti si l'appareil est modeste, immobile si « mouvement réduit ».
import * as THREE from 'three';
import { createStage, reduced } from './_stage.js';

const canvas = document.getElementById('hero');
if (canvas) {
  const ACC = new THREE.Color('#6a8dff'), CY = new THREE.Color('#5fe3d0');
  const pointer = { x: 0, y: 0 };
  const rig = new THREE.Group(); const lens = new THREE.Group(); const rings = []; let grid = null, pts = null, glow = null; const ripples = [];
  const st = createStage({ canvas, host: document.body, fov: 38, near: 0.1, far: 120, dprMax: 1.75,
    update(t, dt, s) {
      const k = Math.min(1, dt * 2);
      s.camera.position.x += (pointer.x * 0.35 - s.camera.position.x) * k; s.camera.position.y += (1.1 + pointer.y * 0.2 - s.camera.position.y) * k; s.camera.lookAt(0, 0.9, 0);
      rings.forEach((r, i) => { r.rotation.z = t * (0.08 + i * 0.035) * (i % 2 ? -1 : 1); r.material.opacity = 0.5 + 0.25 * Math.sin(t * 0.9 + i); });
      lens.scale.setScalar(.82 + 0.02 * Math.sin(t * 1.3)); lens.rotation.y = -.5 + Math.sin(t * .22) * .12 + pointer.x * .08; lens.rotation.x = .08 + pointer.y * .05; pts.rotation.y = t * 0.012;
      ripples.forEach((r, i) => { const p = ((t * .16) + i / ripples.length) % 1; r.scale.setScalar(.6 + p * 10); r.material.opacity = (1 - p) * (1 - p) * .55; });
      glow.material.opacity = .85 + .1 * Math.sin(t * 1.7);
    },
    onResize(w, h, s) { const narrow = w / h < 0.9; s.camera.position.z = narrow ? 11.5 : 8.2; rig.position.set(narrow ? 0 : 2.8, narrow ? 1.9 : 0, 0); },
  });
  if (!st) { canvas.remove(); } else {
    const { scene, camera } = st; scene.fog = new THREE.Fog(0x07090c, 9, 28); camera.position.set(0, 1.1, 8.2);
    addEventListener('pointermove', (e) => { pointer.x = (e.clientX / innerWidth - 0.5) * 2; pointer.y = -(e.clientY / innerHeight - 0.5) * 2; st.invalidate(); }, { passive: true });
    scene.add(rig); rig.add(lens); lens.position.y = 1.3;
    // Objectif : anneaux concentriques (tores fins) + repères de visée + cœur.
    [[1.9, .012], [1.55, .02], [1.22, .014], [.9, .03], [.56, .016]].forEach(([r, tube], i) => {
      const m = new THREE.Mesh(new THREE.TorusGeometry(r, tube, 8, 160), new THREE.MeshBasicMaterial({ color: i % 2 ? CY : ACC, transparent: true, opacity: .6, blending: THREE.AdditiveBlending, depthWrite: false }));
      m.position.z = -i * .16; lens.add(m); rings.push(m);
      if (i === 1 || i === 3) for (let k = 0; k < 4; k++) { const tick = new THREE.Mesh(new THREE.BoxGeometry(.06, .22, .01), new THREE.MeshBasicMaterial({ color: ACC, transparent: true, opacity: .55, blending: THREE.AdditiveBlending })); const a = k * Math.PI / 2; tick.position.set(Math.cos(a) * (r + .18), Math.sin(a) * (r + .18), 0); tick.rotation.z = a + Math.PI / 2; m.add(tick); }
    });
    
    
    // Cœur lumineux (halo dégradé) et ondes de détection qui s'étendent sur le sol.
    const gc = document.createElement('canvas'); gc.width = gc.height = 128; const g = gc.getContext('2d'); const gr = g.createRadialGradient(64, 64, 0, 64, 64, 64);
    gr.addColorStop(0, 'rgba(160,185,255,1)'); gr.addColorStop(.25, 'rgba(106,141,255,.55)'); gr.addColorStop(1, 'rgba(106,141,255,0)'); g.fillStyle = gr; g.fillRect(0, 0, 128, 128);
    glow = new THREE.Sprite(new THREE.SpriteMaterial({ map: new THREE.CanvasTexture(gc), transparent: true, blending: THREE.AdditiveBlending, depthWrite: false })); glow.scale.set(2.6, 2.6, 1); lens.add(glow);
    for (let i = 0; i < 4; i++) { const rg = new THREE.RingGeometry(.985, 1, 128); rg.rotateX(-Math.PI / 2); const r = new THREE.Mesh(rg, new THREE.MeshBasicMaterial({ color: i % 2 ? CY : ACC, transparent: true, opacity: 0, blending: THREE.AdditiveBlending, depthWrite: false })); r.position.y = -.88; rig.add(r); ripples.push(r); }
    // Sol quadrillé.
    grid = new THREE.GridHelper(44, 44, 0x3a4a7a, 0x1b2440); grid.position.set(0, -.9, -4); grid.material.transparent = true; grid.material.opacity = .5; scene.add(grid);
    // Poussière lumineuse.
    const N = 220, pos = new Float32Array(N * 3);
    for (let i = 0; i < N; i++) { pos[i * 3] = (Math.random() - .5) * 26; pos[i * 3 + 1] = Math.random() * 7 - .6; pos[i * 3 + 2] = -Math.random() * 18 + 3; }
    const pg = new THREE.BufferGeometry(); pg.setAttribute('position', new THREE.BufferAttribute(pos, 3));
    pts = new THREE.Points(pg, new THREE.PointsMaterial({ color: 0x9db4ff, size: .045, transparent: true, opacity: .55, sizeAttenuation: true, depthWrite: false, blending: THREE.AdditiveBlending })); scene.add(pts);
    st.still = reduced(); st.start(); if (st.still) st.invalidate();
  }
}
