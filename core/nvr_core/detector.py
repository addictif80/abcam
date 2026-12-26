"""Détecteurs de mouvement : un FFmpeg par caméra lit le flux SECONDAIRE de go2rtc (image 160×90 en niveaux de gris, 4 i/s) ;
l'analyse (motion.Analyzer) tourne en Python/NumPy. Pause pendant et juste après tout mouvement PTZ (le fond change)."""
import logging
import os
import shutil
import subprocess
import threading
import time

import numpy as np

from .motion import ANALYSIS_FPS, H, W, Analyzer, DetectCfg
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

    def _on_frame(self, frame: np.ndarray):
        now = self.mgr.clock()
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

    def status(self) -> dict:
        return {cid: {"state": t.state, "frames": t.frames, "error": t.last_error} for cid, t in self.threads.items()}

    def shutdown(self) -> None:
        with self.lock:
            for t in list(self.threads.values()):
                t.stop()
            self.threads.clear()
