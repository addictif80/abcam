"""Extraction d'images et d'extraits depuis les segments enregistrés (SANS réencodage pour les vidéos) :
instantané à un instant donné, export d'une plage (concaténation de segments), purge des exports expirés."""
import logging
import subprocess
import tempfile
import threading
import time
from datetime import datetime, timedelta, timezone
from pathlib import Path

from .db import Db, from_db, to_db  # noqa: F401 — to_db réexporté pour les tests
from .storage import volume_ready

log = logging.getLogger("nvr.media")
MAX_EXPORT_S = 30 * 60


def segments_for(db: Db, root: Path, cam: int, w0: datetime, w1: datetime) -> list[tuple[datetime, datetime, str]]:
    rows = db.query("SELECT start_at, end_at, path FROM segments WHERE camera_id = ? AND start_at < ? AND end_at > ? ORDER BY start_at", (cam, to_db(w1), to_db(w0)))
    return [(from_db(r["start_at"]), from_db(r["end_at"]), str(root / r["path"])) for r in rows if (root / r["path"]).is_file()]


def frame_at(db: Db, root: str, cam: int, at: datetime, ffmpeg: str = "ffmpeg", require_mount: bool = True, width: int = 0) -> bytes | None:
    """Image JPEG de la caméra à l'instant `at` (segment qui le contient) ; None s'il n'y a pas d'enregistrement à cet instant."""
    if not volume_ready(root, require_mount):
        return None
    r = Path(root)
    segs = segments_for(db, r, cam, at, at + timedelta(milliseconds=1))
    if not segs:
        return None
    start, _, path = segs[-1]
    off = max(0.0, (at - start).total_seconds())
    scale = ["-vf", f"scale={int(width)}:-2"] if width else []
    try:
        out = subprocess.run([ffmpeg, "-hide_banner", "-loglevel", "error", "-ss", f"{off:.3f}", "-i", path, "-frames:v", "1", *scale, "-q:v", "4" if width else "2", "-f", "image2pipe", "-vcodec", "mjpeg", "pipe:1"],
                             capture_output=True, timeout=30)
    except (OSError, subprocess.TimeoutExpired):
        return None
    return out.stdout if out.returncode == 0 and out.stdout[:2] == b"\xff\xd8" else None


def build_mp4(files: list[tuple[datetime, datetime, str]], w0: datetime, w1: datetime, out: Path, ffmpeg: str = "ffmpeg", timeout: int = 300) -> bool:
    """Assemble [w0, w1] depuis les segments (copie des flux). La coupe se fait sur l'image clé précédente : l'extrait peut commencer un peu avant."""
    if not files:
        return False
    offset = max(0.0, (w0 - files[0][0]).total_seconds())
    with tempfile.NamedTemporaryFile("w", suffix=".txt", delete=False) as lst:
        for f in files:
            lst.write(f"file '{f[2]}'\n")
    try:
        ok = subprocess.run([ffmpeg, "-hide_banner", "-loglevel", "error", "-y", "-f", "concat", "-safe", "0", "-i", lst.name, "-ss", f"{offset:.2f}", "-t", f"{(w1 - w0).total_seconds():.2f}",
                             "-c", "copy", "-movflags", "+faststart", str(out)], capture_output=True, timeout=timeout).returncode == 0
    except (OSError, subprocess.TimeoutExpired):
        ok = False
    finally:
        Path(lst.name).unlink(missing_ok=True)
    if not (ok and out.exists() and out.stat().st_size > 0):
        out.unlink(missing_ok=True)
        return False
    return True


class Exporter:
    """Exports demandés par Laravel (ligne `exports`) : un travail à la fois par exportation, deux en parallèle au plus."""

    def __init__(self, db: Db, root: str, require_mount: bool, ffmpeg: str = "ffmpeg"):
        self.db, self.root, self.require_mount, self.ffmpeg = db, Path(root), require_mount, ffmpeg
        self.sem = threading.Semaphore(2)

    def start(self, export_id: int) -> bool:
        row = self.db.one("SELECT id, status FROM exports WHERE id = ?", (export_id,))
        if not row or row["status"] != "pending":
            return False
        self.db.execute("UPDATE exports SET status = 'running' WHERE id = ? AND status = 'pending'", (export_id,))
        threading.Thread(target=self._run, args=(export_id,), daemon=True, name=f"export-{export_id}").start()
        return True

    def _fail(self, eid: int, msg: str) -> None:
        self.db.execute("UPDATE exports SET status = 'failed', error = ? WHERE id = ?", (msg[:190], eid))

    def _run(self, eid: int) -> None:
        with self.sem:
            try:
                e = self.db.one("SELECT camera_id, from_at, to_at FROM exports WHERE id = ?", (eid,))
                if not e or not volume_ready(str(self.root), self.require_mount):
                    return self._fail(eid, "volume vidéo absent")
                w0, w1 = from_db(e["from_at"]), from_db(e["to_at"])
                if not (0 < (w1 - w0).total_seconds() <= MAX_EXPORT_S):
                    return self._fail(eid, "durée invalide (30 min maximum)")
                files = segments_for(self.db, self.root, int(e["camera_id"]), w0, w1)
                if not files:
                    return self._fail(eid, "aucun enregistrement sur cette plage")
                (self.root / "ev" / "exports").mkdir(parents=True, exist_ok=True)
                rel = f"ev/exports/{eid}.mp4"
                if not build_mp4(files, w0, w1, self.root / rel, self.ffmpeg):
                    return self._fail(eid, "assemblage impossible")
                self.db.execute("UPDATE exports SET status = 'done', path = ?, size = ? WHERE id = ?", (rel, (self.root / rel).stat().st_size, eid))
            except Exception as ex:  # noqa: BLE001
                log.exception("export %s", eid)
                self._fail(eid, f"erreur inattendue ({type(ex).__name__})")

    def purge(self, now: datetime) -> int:
        """Supprime les exports expirés (fichier + ligne) et les images de chronologie en cache de plus d'une heure."""
        if not volume_ready(str(self.root), self.require_mount):
            return 0
        n = 0
        cache = self.root / "ev" / "tl"
        if cache.is_dir():
            old = time.time() - 3600
            for f in cache.glob("cam*/*.jpg"):
                try:
                    if f.stat().st_mtime < old:
                        f.unlink()
                except OSError:
                    pass
        for r in self.db.query("SELECT id, path FROM exports WHERE expires_at < ?", (to_db(now),)):
            if r["path"]:
                (self.root / r["path"]).unlink(missing_ok=True)
            self.db.execute("DELETE FROM exports WHERE id = ?", (r["id"],))
            n += 1
        return n


def cached_frame(db: Db, root: str, cam: int, at: datetime, width: int, ffmpeg: str = "ffmpeg", require_mount: bool = True) -> str | None:
    """Image de chronologie (survol, instantané) mise en cache sous ev/tl ; renvoie le chemin RELATIF au volume, ou None (pas d'enregistrement)."""
    if not volume_ready(root, require_mount):
        return None
    ms = int(at.timestamp() * 1000)
    rel = f"ev/tl/cam{cam}/{ms}_{width}.jpg"
    p = Path(root) / rel
    if p.is_file() and p.stat().st_size > 0:
        return rel
    jpg = frame_at(db, root, cam, at, ffmpeg, require_mount, width)
    if not jpg:
        return None
    p.parent.mkdir(parents=True, exist_ok=True)
    tmp = p.with_suffix(".tmp")
    tmp.write_bytes(jpg)
    tmp.replace(p)
    return rel
