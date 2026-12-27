"""Détecteurs de mouvement : un FFmpeg par caméra lit le flux SECONDAIRE de go2rtc (image 160×90 en niveaux de gris, 4 i/s) ;
l'analyse (motion.Analyzer) tourne en Python/NumPy. Pause pendant et juste après tout mouvement PTZ (le fond change)."""
import collections
import logging
import os
import shutil
import subprocess
import threading
import time

import numpy as np

from .motion import ANALYSIS_FPS, H, W, Analyzer, DetectCfg, _components
from .recorder import BACKOFF

log = logging.getLogger("nvr.detect")
PTZ_SETTLE_S = 5.0          # après un mouvement PTZ, on n'analyse pas (et on réapprend le fond)


class MotionThread(threading.Thread):
    def __init__(self, mgr: "MotionManager", cam: int, cfg: DetectCfg):
        super().__init__(daemon=True, name=f"motion-cam{cam}")
        self.mgr, self.cam, self.cfg = mgr, cam, cfg
        self.analyzer = Analyzer(cfg)
        self._stop_evt = threading.Event()
        self.proc: subprocess.Popen | None = None
        self.state, self.frames, self.last_error = "starting", 0, None
        self.bg: collections.deque = collections.deque(maxlen=12)       # ~3 s d'images : sert à localiser le mouvement DANS l'image d'événement (fond = médiane)

    def stop(self):
        self._stop_evt.set()
        if self.proc and self.proc.poll() is None:
            self.proc.terminate()
        self.join(6)

    def _cmd(self) -> list[str]:
        return [self.mgr.ffmpeg, "-hide_banner", "-loglevel", "error", "-nostdin", "-rtsp_transport", "tcp", "-i", f"rtsp://127.0.0.1:{self.mgr.rtsp_port}/cam{self.cam}_sub",
                "-an", "-vf", f"fps={ANALYSIS_FPS},scale={W}:{H},format=gray", "-f", "rawvideo", "pipe:1"]

    def run(self):
        attempt = 0
        while not self._stop_evt.is_set():
            t0 = time.monotonic()
            self.proc = subprocess.Popen(self._cmd(), stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, bufsize=W * H * 4)
            self.state = "analysing"
            last_frame = time.monotonic()
            watchdog = threading.Thread(target=self._watch, args=(self.proc,), daemon=True)
            watchdog.start()
            try:
                while not self._stop_evt.is_set():
                    buf = self.proc.stdout.read(W * H)
                    if len(buf) < W * H:
                        break
                    last_frame = time.monotonic()
                    self.frames += 1
                    self._on_frame(np.frombuffer(buf, np.uint8).reshape(H, W))
            finally:
                if self.proc.poll() is None:
                    self.proc.terminate()
            if self._stop_evt.is_set():
                break
            self.mgr.events.end(self.cam, self.mgr.clock())      # flux perdu : l'événement en cours est clos
            self.state, self.last_error = "backoff", "flux secondaire interrompu"
            attempt = 0 if time.monotonic() - t0 > 60 else attempt + 1
            self._stop_evt.wait(BACKOFF[min(attempt, len(BACKOFF) - 1)])
        self.state = "stopped"

    def _watch(self, proc):
        """Flux figé : plus aucune image depuis 20 s alors que FFmpeg vit encore → on le relance."""
        last = self.frames
        while proc.poll() is None and not self._stop_evt.is_set():
            time.sleep(10)
            if self.frames == last and proc.poll() is None:
                self.last_error = "flux secondaire figé"
                proc.kill()
                return
            last = self.frames

    def locate(self, jpeg: bytes) -> list | None:
        """Cadre du mouvement tel qu'il est DANS cette image (prise une fraction de seconde après la détection : l'objet a pu bouger).
        Fond = médiane des dernières images de l'analyse ; ce qui diffère du fond = l'objet à sa place actuelle. None si rien de fiable (objet immobile depuis des secondes, scène instable…)."""
        frames = list(self.bg)
        if len(frames) < 5:
            return None
        try:
            r = subprocess.run([self.mgr.ffmpeg, "-hide_banner", "-loglevel", "error", "-i", "pipe:0", "-vf", f"scale={W}:{H},format=gray", "-frames:v", "1", "-f", "rawvideo", "pipe:1"], input=jpeg, capture_output=True, timeout=10)
        except (OSError, subprocess.SubprocessError):
            return None
        if r.returncode != 0 or len(r.stdout) != W * H:
            return None
        cur = np.frombuffer(r.stdout, np.uint8).reshape(H, W).astype(np.float32)
        bgm = np.median(np.stack(frames).astype(np.float32), axis=0)
        a = self.analyzer
        changed = (np.abs(cur - bgm) > a.cfg.pixel_threshold) & a.mask
        blocks = changed.reshape(H // 2, 2, W // 2, 2).sum(axis=(1, 3)) >= 3
        if float(blocks.sum()) * 4 / a.area_px > Analyzer.GLOBAL:        # changement global (lumière…) : pas de cadre
            return None
        # « Fantôme » : si l'objet était immobile dans le fond puis est parti, l'image diffère du fond à son ANCIENNE place aussi. L'objet réel est là où il y a du mouvement
        # dans les toutes dernières images ; on garde les zones qui touchent ce mouvement récent (s'il n'y en a pas, on garde tout : objet arrêté).
        recent = (np.abs(frames[-1].astype(np.float32) - frames[-2].astype(np.float32)) > a.cfg.pixel_threshold) & a.mask
        rb = recent.reshape(H // 2, 2, W // 2, 2).sum(axis=(1, 3)) >= 3
        if rb.any():
            pad = np.pad(rb, 3)
            near = np.zeros_like(rb)
            for dy in range(7):
                for dx in range(7):
                    near |= pad[dy:dy + rb.shape[0], dx:dx + rb.shape[1]]
            keep = np.zeros_like(blocks)
            for cells, _ in _components(blocks):
                if sum(1 for x, y in cells if near[y, x]) > 0:
                    for x, y in cells:
                        keep[y, x] = True
            if keep.any():
                blocks = keep
        return a._bbox(blocks)

    def _on_frame(self, frame: np.ndarray):
        now = self.mgr.clock()
        self.bg.append(frame.copy())
        if now - self.mgr.last_ptz.get(self.cam, 0.0) < PTZ_SETTLE_S:
            self.analyzer.reset()                               # la caméra bouge : le fond n'est plus valable, pas de détection
            return
        for d in self.analyzer.feed(frame, now):
            if d.kind == "start":
                self.mgr.events.start(self.cam, d.at, d.area, d.bbox)
            else:
                self.mgr.events.end(self.cam, d.at)
        self.mgr.events.rollover(self.cam, now)


class MotionManager:
    def __init__(self, events, rtsp_port: int, last_ptz: dict, ffmpeg: str | None = None, clock=time.time):
        self.events, self.rtsp_port, self.last_ptz, self.clock = events, rtsp_port, last_ptz, clock
        self.ffmpeg = ffmpeg or shutil.which("ffmpeg") or "ffmpeg"
        self.threads: dict[int, MotionThread] = {}
        self.lock = threading.Lock()
        if hasattr(events, "locator"):
            events.locator = self.locate

    def apply(self, cfgs: dict[int, DetectCfg]) -> None:
        with self.lock:
            want = {c: g for c, g in cfgs.items() if g.enabled}
            for cid in [c for c in self.threads if c not in want or self.threads[c].cfg != want[c]]:
                t = self.threads.pop(cid)
                t.stop()
                self.events.end(cid, self.clock())
            for cid, cfg in want.items():
                if cid not in self.threads:
                    self.threads[cid] = MotionThread(self, cid, cfg)
                    self.threads[cid].start()

    def locate(self, cam: int, jpeg: bytes) -> list | None:
        t = self.threads.get(cam)
        return t.locate(jpeg) if t else None

    def status(self) -> dict:
        return {cid: {"state": t.state, "frames": t.frames, "error": t.last_error} for cid, t in self.threads.items()}

    def shutdown(self) -> None:
        with self.lock:
            for t in list(self.threads.values()):
                t.stop()
            self.threads.clear()
