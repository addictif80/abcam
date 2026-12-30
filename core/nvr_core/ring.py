"""Tampon glissant : FFmpeg écrit en continu de PETITS segments (2 s) dans un dossier temporaire en mémoire (tmpfs) pour une caméra qui
n'enregistre pas en continu ; seuls les derniers `keep_s` secondes sont conservés. Sert à fournir l'AVANT d'un événement."""
import logging
import os
import shutil
import subprocess
import threading
import time
from datetime import datetime, timedelta, timezone
from pathlib import Path

from .recorder import BACKOFF, parse_name

log = logging.getLogger("nvr.ring")
SEG = 2


def audio_args(audio: bool) -> list[str]:
    """Son du tampon : coupé par défaut ; si la caméra enregistre le son, PCM A-law → AAC (comme l'enregistrement continu). « ? » : pas d'erreur si la caméra n'a pas de son."""
    return ["-map", "0:a:0?", "-c:a", "aac", "-b:a", "64k", "-ar", "16000", "-ac", "1"] if audio else ["-an"]


class Ring:
    def __init__(self, base: str, rtsp_port: int, keep_s: int = 150, ffmpeg: str | None = None):
        self.base, self.rtsp_port, self.keep_s = Path(base), rtsp_port, keep_s
        self.ffmpeg = ffmpeg or shutil.which("ffmpeg") or "ffmpeg"
        self.procs: dict[int, "_RingProc"] = {}
        self.audio: dict[int, bool] = {}              # caméra -> le son est conservé dans le tampon (réglage « enregistrer le son » de la caméra)
        self.lock = threading.Lock()

    def apply(self, cams) -> None:
        """`cams` : ensemble de caméras, ou dictionnaire caméra -> son conservé (True / False). Un changement du réglage du son relance le tampon de cette caméra."""
        want = {c: False for c in cams} if not isinstance(cams, dict) else {c: bool(a) for c, a in cams.items()}
        with self.lock:
            for cid in [c for c in self.procs if c not in want or self.audio.get(c) != want[c]]:
                self.procs.pop(cid).stop()
            self.audio = dict(want)
            for cid in want:
                if cid not in self.procs:
                    self.procs[cid] = _RingProc(self, cid, want[cid])
                    self.procs[cid].start()

    def files(self, cam: int, w0: datetime, w1: datetime) -> list[tuple[datetime, datetime, str]]:
        """(début, fin, chemin) des segments du tampon couvrant [w0, w1]. Le dernier segment (en cours d'écriture) est exclu."""
        d = self.base / f"cam{cam}"
        items = []
        for f in sorted(d.glob("*.mp4")) if d.is_dir() else []:
            s = parse_name(f.name)
            if s:
                items.append((s, f))
        out = []
        for i, (s, f) in enumerate(items[:-1]):                     # le dernier est en cours
            e = items[i + 1][0] if items[i + 1][0] > s else s + timedelta(seconds=SEG)
            e = min(e, s + timedelta(seconds=SEG + 1))
            if s < w1 and e > w0:
                out.append((s, e, str(f)))
        return out

    def prune(self) -> None:
        cut = datetime.now(timezone.utc) - timedelta(seconds=self.keep_s)
        for d in self.base.glob("cam*"):
            for f in d.glob("*.mp4"):
                s = parse_name(f.name)
                if s and s < cut:
                    f.unlink(missing_ok=True)

    def shutdown(self) -> None:
        with self.lock:
            for p in list(self.procs.values()):
                p.stop()
            self.procs.clear()


class _RingProc(threading.Thread):
    def __init__(self, ring: Ring, cam: int, audio: bool = False):
        super().__init__(daemon=True, name=f"ring-cam{cam}")
        self.ring, self.cam, self.audio = ring, cam, audio
        self._stop_evt = threading.Event()
        self.proc: subprocess.Popen | None = None

    def stop(self):
        self._stop_evt.set()
        if self.proc and self.proc.poll() is None:
            self.proc.terminate()
        self.join(5)

    def run(self):
        d = self.ring.base / f"cam{self.cam}"
        attempt = 0
        while not self._stop_evt.is_set():
            d.mkdir(parents=True, exist_ok=True)
            cmd = [self.ring.ffmpeg, "-hide_banner", "-loglevel", "error", "-nostdin", "-rtsp_transport", "tcp", "-fflags", "+genpts",
                   "-i", f"rtsp://127.0.0.1:{self.ring.rtsp_port}/cam{self.cam}_main", "-map", "0:v:0", "-c:v", "copy", *audio_args(self.audio),
                   "-f", "segment", "-segment_time", str(SEG), "-segment_atclocktime", "1", "-reset_timestamps", "1", "-strftime", "1",
                   "-segment_format", "mp4", "-segment_format_options", "movflags=+frag_keyframe+empty_moov+default_base_moof", str(d / "%Y%m%dT%H%M%SZ.mp4")]
            t0 = time.monotonic()
            self.proc = subprocess.Popen(cmd, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, env={**os.environ, "TZ": "UTC"})
            while self.proc.poll() is None and not self._stop_evt.is_set():
                self._stop_evt.wait(2)
                self.ring.prune()
            if self._stop_evt.is_set():
                break
            attempt = 0 if time.monotonic() - t0 > 60 else attempt + 1
            self._stop_evt.wait(BACKOFF[min(attempt, len(BACKOFF) - 1)])
        if self.proc and self.proc.poll() is None:
            self.proc.terminate()
