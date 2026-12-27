"""Enregistrement : un FFmpeg supervisé par caméra, vidéo non réencodée (copie), segments MP4 fragmentés d'une minute alignés sur l'horloge.
FFmpeg lit le flux de go2rtc en local (jamais la caméra directement : une seule connexion par flux caméra). Heures en UTC."""
import logging
import os
import re
import shutil
import subprocess
import threading
import time
from collections import deque
from dataclasses import dataclass
from datetime import datetime, timedelta, timezone
from pathlib import Path

from . import retention, schedule
from . import integrity
from .db import Db, to_db
from .storage import volume_ready

log = logging.getLogger("nvr.recorder")
NAME_RE = re.compile(r"^(\d{8}T\d{6}Z)\.mp4$")
BACKOFF = (1, 2, 4, 8, 15, 30, 60)


def parse_name(name: str) -> datetime | None:
    m = NAME_RE.match(name)
    return datetime.strptime(m.group(1), "%Y%m%dT%H%M%SZ").replace(tzinfo=timezone.utc) if m else None


@dataclass
class RecCfg:
    mode: str = "off"
    audio: bool = False
    pre_s: int = 5
    post_s: int = 15
    schedule: dict | None = None                  # planning hebdomadaire (mode « schedule »)


def parse_cfg(raw) -> RecCfg:
    if not isinstance(raw, dict):
        return RecCfg()
    mode = raw.get("mode") if raw.get("mode") in ("off", "continuous", "event", "schedule") else "off"
    return RecCfg(mode, bool(raw.get("audio")), max(0, min(60, int(raw.get("pre_s") or 5))), max(0, min(300, int(raw.get("post_s") or 15))),
                  raw.get("schedule") if isinstance(raw.get("schedule"), dict) else None)


def build_cmd(ffmpeg: str, rtsp_port: int, cam_id: int, root: str, audio: bool, segment_s: int) -> list[str]:
    """Commande FFmpeg d'une caméra. Aucun secret : la source est le flux local de go2rtc (127.0.0.1)."""
    a = ["-map", "0:a:0?", "-c:a", "aac", "-b:a", "64k", "-ar", "16000", "-ac", "1"] if audio else ["-an"]   # PCM A-law → AAC seulement si activé
    return [ffmpeg, "-hide_banner", "-loglevel", "warning", "-nostdin", "-rtsp_transport", "tcp", "-fflags", "+genpts",
            "-i", f"rtsp://127.0.0.1:{int(rtsp_port)}/cam{int(cam_id)}_main", "-map", "0:v:0", "-c:v", "copy", *a,
            "-f", "segment", "-segment_time", str(int(segment_s)), "-segment_atclocktime", "1", "-reset_timestamps", "1", "-strftime", "1",
            "-segment_format", "mp4", "-segment_format_options", "movflags=+frag_keyframe+empty_moov+default_base_moof",
            "-segment_list", "pipe:1", "-segment_list_type", "csv", f"{root}/rec/cam{int(cam_id)}/%Y%m%dT%H%M%SZ.mp4"]


class Recorder:
    """Supervise le FFmpeg d'UNE caméra : relance progressive (1, 2, 4 … 60 s), détection d'un flux figé (fichier qui ne grossit plus)."""

    def __init__(self, mgr: "RecorderManager", cam_id: int, cfg: RecCfg):
        self.mgr, self.cam_id, self.cfg = mgr, cam_id, cfg
        self.state, self.restarts, self.last_error = "starting", 0, None
        self.stderr = deque(maxlen=15)
        self.proc: subprocess.Popen | None = None
        self._stop = threading.Event()
        self.thread = threading.Thread(target=self._run, daemon=True, name=f"rec-cam{cam_id}")

    def start(self):
        self.thread.start()

    def stop(self, wait: float = 8.0):
        self._stop.set()
        self._kill()
        self.thread.join(wait)

    def _kill(self):
        p = self.proc
        if p and p.poll() is None:
            p.terminate()                      # SIGTERM : FFmpeg ferme proprement le segment en cours
            try:
                p.wait(5)
            except subprocess.TimeoutExpired:
                p.kill()

    def _newest(self) -> Path | None:
        d = Path(self.mgr.root) / "rec" / f"cam{self.cam_id}"
        try:
            files = sorted(d.glob("*.mp4"))
            return files[-1] if files else None
        except OSError:
            return None

    def _read_list(self, proc):
        for line in proc.stdout:
            parts = line.strip().split(",")
            if len(parts) >= 3:
                try:
                    self.mgr.on_segment(self.cam_id, parts[0].split("/")[-1], float(parts[2]) - float(parts[1]), self.cfg.audio)
                except (ValueError, OSError):
                    pass
            self.progress = time.monotonic()

    def _run(self):
        attempt = 0
        while not self._stop.is_set():
            if not self.mgr.volume_ok() or self.mgr.disk_full:
                self.state = "volume_absent" if not self.mgr.volume_ok() else "disk_full"
                self._stop.wait(2)
                continue
            d = Path(self.mgr.root) / "rec" / f"cam{self.cam_id}"
            d.mkdir(parents=True, exist_ok=True)
            cmd = build_cmd(self.mgr.ffmpeg, self.mgr.rtsp_port, self.cam_id, self.mgr.root, self.cfg.audio, self.mgr.segment_s)
            env = {**os.environ, "TZ": "UTC"}
            self.state = "starting"
            t0 = self.progress = time.monotonic()
            self.proc = subprocess.Popen(cmd, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True, env=env)
            threading.Thread(target=self._read_list, args=(self.proc,), daemon=True).start()
            threading.Thread(target=lambda p=self.proc: [self.stderr.append(l.strip()) for l in p.stderr], daemon=True).start()
            last_size, reason = -1, None
            while self.proc.poll() is None and not self._stop.is_set():
                self._stop.wait(1)
                f = self._newest()
                size = f.stat().st_size if f and f.exists() else -1
                if size != last_size and size >= 0:
                    last_size, self.progress = size, time.monotonic()
                if time.monotonic() - t0 > 5:
                    self.state = "recording"
                if self.state == "recording" and time.monotonic() - self.progress > self.mgr.stall_s:
                    reason = f"flux figé depuis {self.mgr.stall_s} s"
                    break
                if not self.mgr.volume_ok() or self.mgr.disk_full:
                    reason = "volume indisponible ou plein"
                    break
            self._kill()
            if self._stop.is_set():
                break
            ran = time.monotonic() - t0
            self.last_error = reason or (list(self.stderr)[-1] if self.stderr else f"FFmpeg arrêté (code {self.proc.returncode})")
            attempt = 0 if ran > 120 else attempt + 1               # une longue marche remet le compteur à zéro
            self.restarts += 1
            self.state = "backoff"
            log.warning("caméra %s : %s ; nouvel essai dans %s s", self.cam_id, self.last_error, BACKOFF[min(attempt, len(BACKOFF) - 1)] if attempt else 1)
            self._stop.wait(BACKOFF[min(max(attempt - 1, 0), len(BACKOFF) - 1)])
        self.state = "stopped"


class RecorderManager:
    def __init__(self, db: Db, root: str, rtsp_port: int = 8554, segment_s: int = 60, ffmpeg: str | None = None, require_mount: bool = True,
                 min_free_pct: float = 3.0, min_free_abs: int = 5 * 2**30, stall_s: int = 30, clock=time.time):
        self.db, self.root, self.rtsp_port, self.segment_s = db, root, rtsp_port, segment_s
        self.ffmpeg = ffmpeg or shutil.which("ffmpeg") or "ffmpeg"
        self.require_mount, self.min_free_pct, self.min_free_abs, self.stall_s, self.clock = require_mount, min_free_pct, min_free_abs, stall_s, clock
        self.recorders: dict[int, Recorder] = {}
        self.disk_full = False
        self.lock = threading.RLock()
        self.last_maintenance = 0.0
        self.extra_maintenance = []                   # rappels supplémentaires (exports expirés, images de chronologie) appelés avec la date
        self.on_tick = []                             # rappels appelés à chaque tick (5 s) : le planning peut changer le mode actif d'une caméra
        self.cams: dict[int, RecCfg] = {}             # configuration reçue (le mode effectif se déduit du planning à l'instant présent)

    def volume_ok(self) -> bool:
        return volume_ready(self.root, self.require_mount)

    def effective_mode(self, cid: int) -> str:
        c = self.cams.get(cid)
        return schedule.effective_mode({"mode": c.mode, "schedule": c.schedule}, self.clock()) if c else "off"

    def apply(self, cams: dict[int, RecCfg]) -> None:
        """Mémorise la configuration puis l'applique à l'instant présent."""
        with self.lock:
            self.cams = dict(cams)
            self.reconcile()

    def reconcile(self) -> None:
        """Démarre / arrête / reconfigure les enregistreurs continus selon le MODE EFFECTIF (mode fixe, ou fenêtre du planning à cet instant).
        Les modes « sur événement » n'utilisent pas d'enregistreur continu : voir eventrec."""
        with self.lock:
            want = {cid: RecCfg("continuous", c.audio, c.pre_s, c.post_s) for cid, c in self.cams.items() if self.effective_mode(cid) == "continuous"}
            for cid in [c for c in self.recorders if c not in want or self.recorders[c].cfg != want[c]]:
                self.recorders.pop(cid).stop()
            for cid, c in want.items():
                if cid not in self.recorders:
                    self.recorders[cid] = Recorder(self, cid, c)
                    self.recorders[cid].start()

    def on_segment(self, cam_id: int, name: str, duration: float, audio: bool = False) -> None:
        """Appelé à chaque segment fermé : inscrit le segment en base (jamais en doublon)."""
        start = parse_name(name)
        f = Path(self.root) / "rec" / f"cam{cam_id}" / name
        if not start or not f.is_file() or f.stat().st_size == 0 or not self.volume_ok():
            return
        rel = f"rec/cam{cam_id}/{name}"
        if self.db.one("SELECT id FROM segments WHERE path = ?", (rel,)):
            return
        self.db.execute("INSERT INTO segments (camera_id, start_at, end_at, path, size, has_audio, locked) VALUES (?,?,?,?,?,?,0)",
                        (cam_id, to_db(start), to_db(start + timedelta(seconds=max(duration, 0.1))), rel, f.stat().st_size, 1 if audio else 0))
        integrity.record("segment", rel)                      # empreinte + journal chaîné (jamais bloquant)
        # Le premier segment après un (re)démarrage contient parfois plus de contenu que de temps réel (tampon de go2rtc) : on rogne sa fin au début
        # de celui-ci pour que la timeline ne contienne jamais deux segments se chevauchant.
        self.db.execute("UPDATE segments SET end_at = ? WHERE camera_id = ? AND start_at < ? AND end_at > ?", (to_db(start), cam_id, to_db(start), to_db(start)))

    def retention_days(self) -> int:
        try:
            return max(1, int(self.db.setting("retention_days", 7)))
        except (ValueError, TypeError):
            return 7

    def free_target(self) -> tuple[int, int]:
        total = shutil.disk_usage(self.root).total
        need = max(self.min_free_abs, int(total * self.min_free_pct / 100))
        return need, int(need * 1.5)

    def tick(self) -> None:
        """Garde-fous (toutes les 5 s) : volume présent, espace libre ; entretien (toutes les 5 min) : purge + réconciliation."""
        for fn in self.on_tick:
            try:
                fn()
            except Exception:  # noqa: BLE001
                log.exception("rappel de supervision")
        self.reconcile()
        if not self.volume_ok():
            return                                    # les enregistreurs se mettent seuls en attente ; rien n'est touché
        need, target = self.free_target()
        if shutil.disk_usage(self.root).free < need:
            retention.free_up(self.db, self.root, target, self.require_mount)
            self.disk_full = shutil.disk_usage(self.root).free < need
            if self.disk_full:
                log.error("disque plein : plus aucune écriture (verrouillés ou rien à purger)")
        else:
            self.disk_full = False
        now = self.clock()
        if now - self.last_maintenance >= 300:
            self.last_maintenance = now
            dt = datetime.fromtimestamp(now, timezone.utc)
            try:
                retention.purge_expired(self.db, self.root, dt, self.retention_days(), self.require_mount)
                active = {f"rec/cam{c}/{r._newest().name}" for c, r in self.recorders.items() if r._newest()}
                retention.reconcile(self.db, self.root, dt, self.require_mount, active=active)
                for fn in self.extra_maintenance:
                    fn(dt)
            except Exception:  # noqa: BLE001 — l'entretien ne doit jamais arrêter l'enregistrement
                log.exception("entretien du stockage")

    def status(self) -> dict:
        return {"volume": self.volume_ok(), "disk_full": self.disk_full, "cameras": {
            cid: {"state": r.state, "restarts": r.restarts, "error": r.last_error} for cid, r in self.recorders.items()}}

    def run_forever(self, stop: threading.Event, period: float = 5.0) -> None:
        while not stop.wait(period):
            try:
                self.tick()
            except Exception:  # noqa: BLE001
                log.exception("erreur de supervision")

    def shutdown(self) -> None:
        with self.lock:
            for r in list(self.recorders.values()):
                r.stop()
            self.recorders.clear()
