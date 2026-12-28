"""Rétention, purge, espace libre et réconciliation disque ↔ base.
RÈGLE ABSOLUE : rien n'est écrit ni supprimé si le volume n'est pas monté et initialisé (voir storage.volume_ready)."""
import logging
import os
import shutil
import subprocess
from datetime import datetime, timedelta, timezone
from pathlib import Path

from . import integrity
from .db import Db, from_db, to_db
from .storage import volume_ready

log = logging.getLogger("nvr.retention")
NAME_OK = __import__("re").compile(r"^cam(\d{1,6})/(\d{8}T\d{6}Z)\.mp4$")


def _unlink(root: Path, rel: str) -> bool:
    """Supprime un fichier relatif au volume, uniquement s'il reste DANS le volume (jamais de .. ni de lien sortant)."""
    p = (root / rel)
    try:
        real = p.resolve()
        if root.resolve() not in real.parents:
            return False
        p.unlink()
        integrity.note_deleted(rel)                  # suppression LÉGITIME inscrite au journal : un fichier qui disparaît sans cette trace est signalé
        return True
    except FileNotFoundError:
        return True
    except OSError as e:
        log.warning("suppression impossible %s : %s", rel, e)
        return False


def purge_expired(db: Db, root: str, now: datetime, days: int, require_mount: bool = True, batch: int = 500) -> dict:
    """Segments et événements plus vieux que `days` jours, non verrouillés."""
    if not volume_ready(root, require_mount):
        return {"skipped": "volume absent"}
    r, cutoff = Path(root), to_db(now - timedelta(days=days))
    out = {"segments": 0, "events": 0}
    for row in db.query("SELECT id, path FROM segments WHERE start_at < ? AND locked = 0 ORDER BY start_at LIMIT ?", (cutoff, batch)):
        if _unlink(r, row["path"]):
            db.execute("DELETE FROM segments WHERE id = ?", (row["id"],))
            out["segments"] += 1
    for row in db.query("SELECT id, image_path, thumb_path, clip_path, bbox_image_path FROM events WHERE started_at < ? AND locked = 0 ORDER BY started_at LIMIT ?", (cutoff, batch)):
        if all(_unlink(r, row[k]) for k in ("image_path", "thumb_path", "clip_path", "bbox_image_path") if row[k]):
            db.execute("DELETE FROM events WHERE id = ?", (row["id"],))
            out["events"] += 1
    return out


def purge_all(db: Db, root: str, now: datetime, include_locked: bool = False, require_mount: bool = True, grace_s: int = 150, batch: int = 500, progress=None, should_stop=None) -> dict:
    """Supprime TOUS les enregistrements et événements LOCAUX (fichiers, images, clips et lignes de la base). Action demandée explicitement par un super-administrateur.
    Épargnés : les éléments verrouillés (sauf `include_locked`) et le segment en cours d'écriture (moins de `grace_s` secondes). Ne touche JAMAIS à la copie hors site.
    Chaque suppression est inscrite au journal d'intégrité (suppression légitime). Rien n'est fait si le volume n'est pas monté."""
    if not volume_ready(root, require_mount):
        return {"skipped": "volume absent", "segments": 0, "events": 0, "failed": 0, "bytes": 0}
    r = Path(root)
    recent = to_db(now - timedelta(seconds=grace_s))
    lock_sql = "" if include_locked else " AND locked = 0"
    out = {"segments": 0, "events": 0, "failed": 0, "bytes": 0, "kept_recent": 0}
    failed_ids: set[int] = set()
    while not (should_stop and should_stop()):
        skip = sorted(failed_ids) or [0]
        marks = ",".join("?" * len(skip))
        rows = db.query(f"SELECT id, path, size FROM segments WHERE end_at < ?{lock_sql} AND id NOT IN ({marks}) ORDER BY start_at LIMIT ?", (recent, *skip, batch))   # nosec B608 : seuls des « ? » sont assemblés
        if not rows:
            break
        for row in rows:
            if _unlink(r, row["path"]):
                db.execute("DELETE FROM segments WHERE id = ?", (row["id"],))
                out["segments"] += 1
                out["bytes"] += int(row["size"] or 0)
            else:
                failed_ids.add(int(row["id"]))
                out["failed"] += 1
        if progress:
            progress(dict(out))
    failed_ev: set[int] = set()
    while not (should_stop and should_stop()):
        skip = sorted(failed_ev) or [0]
        marks = ",".join("?" * len(skip))
        rows = db.query(f"SELECT id, image_path, thumb_path, clip_path, bbox_image_path FROM events WHERE started_at < ?{lock_sql} AND id NOT IN ({marks}) ORDER BY started_at LIMIT ?", (recent, *skip, batch))   # nosec B608
        if not rows:
            break
        for row in rows:
            if all(_unlink(r, row[k]) for k in ("image_path", "thumb_path", "clip_path", "bbox_image_path") if row[k]):
                db.execute("DELETE FROM events WHERE id = ?", (row["id"],))
                out["events"] += 1
            else:
                failed_ev.add(int(row["id"]))
                out["failed"] += 1
        if progress:
            progress(dict(out))
    out["kept_recent"] = int((db.one("SELECT COUNT(*) AS n FROM segments WHERE end_at >= ?", (recent,)) or {"n": 0})["n"])
    return out


def free_up(db: Db, root: str, target_free: int, require_mount: bool = True, batch: int = 100) -> int:
    """Libère de l'espace en supprimant les plus anciens segments NON verrouillés jusqu'à `target_free` octets libres."""
    if not volume_ready(root, require_mount):
        return 0
    r, n = Path(root), 0
    while shutil.disk_usage(root).free < target_free:
        rows = db.query("SELECT id, path FROM segments WHERE locked = 0 ORDER BY start_at LIMIT ?", (batch,))
        if not rows:
            break
        for row in rows:
            if _unlink(r, row["path"]):
                db.execute("DELETE FROM segments WHERE id = ?", (row["id"],))
                n += 1
            if shutil.disk_usage(root).free >= target_free:
                break
    return n


def probe_duration(path: str) -> float | None:
    try:
        out = subprocess.run(["ffprobe", "-v", "error", "-show_entries", "format=duration", "-of", "csv=p=0", path], capture_output=True, text=True, timeout=15)
        return float(out.stdout.strip()) if out.returncode == 0 and out.stdout.strip() else None
    except (OSError, ValueError, subprocess.TimeoutExpired):
        return None


def reconcile(db: Db, root: str, now: datetime, require_mount: bool = True, grace_s: int = 150, probe=probe_duration, active: set | None = None) -> dict:
    """Remet d'accord disque et base :
    - ligne sans fichier  → ligne supprimée (sauf verrouillée : signalée, jamais effacée silencieusement) ;
    - fichier sans ligne  → indexé (reprise après crash), sauf s'il est en cours d'écriture (récent) ;
    - fichier vide / illisible → supprimé."""
    if not volume_ready(root, require_mount):
        return {"skipped": "volume absent"}
    r, out = Path(root), {"rows_removed": 0, "indexed": 0, "bad_files": 0, "locked_missing": 0}
    known = {row["path"]: row for row in db.query("SELECT id, path, locked FROM segments")}
    for rel, row in known.items():
        if not (r / rel).exists():
            if row["locked"]:
                out["locked_missing"] += 1
                log.error("segment verrouillé introuvable : %s", rel)
            else:
                db.execute("DELETE FROM segments WHERE id = ?", (row["id"],))
                out["rows_removed"] += 1
    rec = r / "rec"
    for camdir in sorted(rec.glob("cam*")) if rec.is_dir() else []:
        for f in sorted(camdir.glob("*.mp4")):
            rel = f"rec/{camdir.name}/{f.name}"
            m = NAME_OK.match(f"{camdir.name}/{f.name}")
            if rel in known or not m:
                continue
            st = f.stat()
            if now.timestamp() - st.st_mtime < grace_s or (active and rel in active):
                continue                       # probablement en cours d'écriture
            dur = probe(str(f)) if st.st_size > 0 else None
            if not dur:
                out["bad_files"] += 1
                _unlink(r, rel)
                continue
            start = datetime.strptime(m.group(2), "%Y%m%dT%H%M%SZ").replace(tzinfo=timezone.utc)
            db.execute("INSERT INTO segments (camera_id, start_at, end_at, path, size, locked) VALUES (?,?,?,?,?,0)",
                       (int(m.group(1)), to_db(start), to_db(start + timedelta(seconds=dur)), rel, st.st_size))
            integrity.record("segment", rel)
            out["indexed"] += 1
    return out
