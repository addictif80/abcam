"""Événements : ligne en base, image capturée à la détection (+ vignette), clip avec pré/post-enregistrement.
Fichiers sous `ev/cam<ID>/` du volume vidéo (rien n'est écrit si le volume n'est pas prêt). Les clips sont assemblés SANS réencodage
depuis les segments enregistrés (mode continu) ou depuis le tampon glissant (caméra qui n'enregistre pas en continu)."""
import json
import logging
import shutil
import subprocess
import tempfile
import threading
import time
from datetime import datetime, timedelta, timezone
from pathlib import Path

from . import integrity
from . import offsite
from .db import Db, from_db, to_db
from .motion import DetectCfg, confidence
from . import media
from .storage import volume_ready

log = logging.getLogger("nvr.events")
STAMP = "%Y%m%dT%H%M%SZ"


def _run(cmd: list[str], timeout: int = 60) -> bool:
    try:
        return subprocess.run(cmd, capture_output=True, timeout=timeout).returncode == 0
    except (OSError, subprocess.TimeoutExpired):
        return False


MAX_EVENT_S = 600          # un mouvement ininterrompu (arbre dans le vent, projecteur) est découpé en événements de 10 minutes au plus


class EventManager:
    def __init__(self, db: Db, root: str, require_mount: bool, frame_grabber, ring=None, segment_s: int = 60, ffmpeg: str | None = None, clock=time.time):
        self.db, self.root, self.require_mount = db, Path(root), require_mount
        self.grab = frame_grabber                  # callable(camera_id) -> jpeg bytes | None (image pleine résolution via go2rtc)
        self.ring, self.segment_s, self.clock = ring, segment_s, clock
        self.ffmpeg = ffmpeg or shutil.which("ffmpeg") or "ffmpeg"
        self.open: dict[int, int] = {}            # caméra -> id de l'événement en cours
        self.open_since: dict[int, float] = {}
        self.cfgs: dict[int, tuple[DetectCfg, int, int]] = {}     # caméra -> (détection, pré-roll, post-roll)
        self.lock = threading.Lock()
        self.on_event = None                      # rappel(event_id, camera_id) : notifications (phase 4), mise en évidence
        self.locator = None                       # callable(camera_id, jpeg) -> bbox | None : localise le mouvement DANS l'image d'événement (MotionManager)
        self.ai = None                            # AiManager : analyse par IA APRÈS coup, jamais bloquante (voir ai.py)
        self.faces = None                         # Faces : reconnaissance de visages LOCALE, après coup, jamais bloquante (voir faces.py)
        self.recorder = None                      # EventRecorder : enregistrement « sur événement » (copie du tampon sur le disque)
        self.mode_of = None                       # callable(camera_id) -> 'continuous' | 'event' | 'off' (mode effectif, planning compris)
        self.last_error: str | None = None        # dernier problème d'image/clip (visible dans /rec/status)
        self.stats = {"images": 0, "images_from_clip": 0, "clips": 0, "image_failures": 0}

    def configure(self, cam: int, cfg: DetectCfg, pre_s: int, post_s: int) -> None:
        self.cfgs[cam] = (cfg, pre_s, post_s)

    # --- cycle de vie d'un événement ------------------------------------------------------------------------------------
    def start(self, cam: int, at: float, area: float, bbox: list | None) -> int:
        cfg, pre, post = self.cfgs.get(cam, (DetectCfg(), 5, 15))
        faces_on = bool(self.faces and self.faces.active_for(cam))                    # la notification attend (brièvement) les noms : l'état « pending » existe dès la création
        eid = self.db.execute("INSERT INTO events (camera_id, started_at, type, confidence, source, bbox, locked, faces_status) VALUES (?,?,?,?,?,?,0,?)",
                              (cam, to_db(datetime.fromtimestamp(at, timezone.utc)), "motion", confidence(area, cfg), "motion", json.dumps(bbox) if bbox else None, "pending" if faces_on else None))
        self.open[cam] = eid
        self.open_since[cam] = at
        if self.recorder:
            self.recorder.on_start(cam, at, pre)
        threading.Thread(target=self._capture, args=(cam, eid, at), daemon=True, name=f"ev-img-{eid}").start()
        if self.ai:
            try:
                self.ai.submit(eid, cam, at)
            except Exception:  # noqa: BLE001 — l'IA ne doit jamais empêcher un événement d'exister
                log.exception("soumission IA")
        if faces_on:
            try:
                self.faces.submit(eid, cam, at)
            except Exception:  # noqa: BLE001 — la reconnaissance ne doit jamais empêcher un événement d'exister
                log.exception("soumission visages")
        if self.on_event:
            try:
                self.on_event(eid, cam)
            except Exception:  # noqa: BLE001
                log.exception("rappel d'événement")
        return eid

    def end(self, cam: int, at: float) -> None:
        eid = self.open.pop(cam, None)
        self.open_since.pop(cam, None)
        if not eid:
            return
        self.db.execute("UPDATE events SET ended_at = ? WHERE id = ?", (to_db(datetime.fromtimestamp(at, timezone.utc)), eid))
        _, pre, post = self.cfgs.get(cam, (DetectCfg(), 5, 15))
        if self.recorder:
            self.recorder.on_end(cam, at, post)
        threading.Thread(target=self._clip, args=(cam, eid, pre, post), daemon=True, name=f"ev-clip-{eid}").start()

    def rollover(self, cam: int, now: float) -> None:
        """Découpe un événement trop long : clôt celui-ci (avec son clip) et en ouvre aussitôt un autre, sans trou."""
        t0 = self.open_since.get(cam)
        if t0 is not None and cam in self.open and now - t0 > MAX_EVENT_S:
            self.end(cam, now)
            self.start(cam, now, 0.03, None)

    def close_all(self, now: float) -> None:
        for cam in list(self.open):
            self.end(cam, now)

    # --- image + vignette -----------------------------------------------------------------------------------------------
    def _ensure_dir(self, cam: int) -> bool:
        """Crée ev/cam<ID>. Sans droit d'écriture (dossier racine appartenant à root), l'erreur est EXPLICITE au lieu d'un échec silencieux."""
        try:
            (self.root / "ev" / f"cam{cam}").mkdir(parents=True, exist_ok=True)
            return True
        except OSError as e:
            self.last_error = f"impossible de créer {self.root}/ev/cam{cam} ({e.strerror}) : relancez install.sh (il crée {self.root}/ev pour nvr-core)"
            log.error(self.last_error)
            return False

    def _paths(self, cam: int, eid: int, started: datetime, ext: str) -> str:
        return f"ev/cam{cam}/{started.strftime(STAMP)}_{eid}{ext}"

    def _capture(self, cam: int, eid: int, at: float) -> None:
        if not volume_ready(str(self.root), self.require_mount):
            self.last_error = "volume vidéo absent : aucune image d'événement"
            log.warning("événement %s : %s", eid, self.last_error)
            return
        try:
            t_grab = time.monotonic()
            jpg = self.grab(cam)
            lag = time.monotonic() - t_grab
            if not jpg or jpg[:2] != b"\xff\xd8":
                self.stats["image_failures"] += 1
                self.last_error = f"caméra {cam} : go2rtc n'a pas fourni d'image (secours : image extraite du clip)"
                log.warning("événement %s : %s", eid, self.last_error)
                return
            started = datetime.fromtimestamp(at, timezone.utc)
            self._refine_box(cam, eid, jpg, at, lag)
            self._store_image(cam, eid, started, jpg)
            self.stats["images"] += 1
        except Exception:  # noqa: BLE001 — un échec d'image n'annule jamais l'événement
            self.stats["image_failures"] += 1
            self.last_error = f"image de l'événement {eid} : erreur inattendue (voir le journal)"
            log.exception("image d'événement %s", eid)

    def _refine_box(self, cam: int, eid: int, jpg: bytes, at: float, lag: float) -> None:
        """Le cadre doit entourer le mouvement DANS l'image enregistrée. L'image est prise après la détection (délai d'obtention + traitement) : pour un objet rapide, le cadre de
        la détection ne correspond plus. On le recalcule sur l'image elle-même ; sans résultat fiable, on ne garde l'ancien cadre que si l'image est quasi simultanée."""
        try:
            ref = self.locator(cam, jpg) if self.locator else None
            if ref is not None:
                self.db.execute("UPDATE events SET bbox = ? WHERE id = ?", (json.dumps(ref), eid))
                self.stats["boxes_refined"] = self.stats.get("boxes_refined", 0) + 1
            elif (self.clock() - at) > 0.6:                      # image trop tardive pour que le cadre de la détection y corresponde : pas de cadre plutôt qu'un faux
                self.db.execute("UPDATE events SET bbox = NULL WHERE id = ?", (eid,))
                self.stats["boxes_dropped"] = self.stats.get("boxes_dropped", 0) + 1
        except Exception:  # noqa: BLE001
            log.exception("cadre de l'événement %s", eid)

    def _store_image(self, cam: int, eid: int, started: datetime, jpg: bytes | None = None, from_file: Path | None = None) -> bool:
        """Écrit l'image (octets JPEG, ou extraite d'un fichier vidéo) + la vignette, puis met la ligne à jour."""
        img, thumb = self._paths(cam, eid, started, ".jpg"), self._paths(cam, eid, started, "_t.jpg")
        if not self._ensure_dir(cam):
            return False
        if jpg is not None:
            (self.root / img).write_bytes(jpg)
        elif from_file is not None:
            if not _run([self.ffmpeg, "-hide_banner", "-loglevel", "error", "-y", "-i", str(from_file), "-frames:v", "1", "-q:v", "2", str(self.root / img)], 30):
                return False
        else:
            return False
        if not (self.root / img).is_file() or (self.root / img).stat().st_size == 0:
            return False
        ok_thumb = _run([self.ffmpeg, "-hide_banner", "-loglevel", "error", "-y", "-i", str(self.root / img), "-vf", "scale=320:-2", "-q:v", "5", str(self.root / thumb)], 20)
        self.db.execute("UPDATE events SET image_path = ?, thumb_path = ? WHERE id = ?", (img, thumb if ok_thumb else None, eid))
        integrity.record("image", img)
        offsite.enqueue("vol", img, "event", 1)                      # copie hors site à la volée (sans effet si désactivée ; jamais bloquant)
        if ok_thumb:
            offsite.enqueue("vol", thumb, "event", 1)
        self._draw_box(cam, eid, started, img)
        return True

    def _draw_box(self, cam: int, eid: int, started: datetime, img: str) -> None:
        """Copie de l'image avec le cadre ROUGE autour du mouvement (si sa position est fiable). L'image d'origine n'est jamais modifiée : preuve intacte."""
        try:
            row = self.db.one("SELECT bbox FROM events WHERE id = ?", (eid,))
            bb = json.loads(row["bbox"]) if row and row["bbox"] else None
            if not (isinstance(bb, list) and len(bb) == 4 and all(isinstance(v, (int, float)) and 0 <= v <= 1 for v in bb) and bb[2] > 0 and bb[3] > 0 and bb[0] + bb[2] <= 1.001 and bb[1] + bb[3] <= 1.001):
                return
            x, y, w, h = (float(v) for v in bb)
            out = self._paths(cam, eid, started, "_b.jpg")
            vf = f"drawbox=x=iw*{x:.4f}:y=ih*{y:.4f}:w=iw*{w:.4f}:h=ih*{h:.4f}:color=red@0.95:t=max(3\\,iw/320)"
            if _run([self.ffmpeg, "-hide_banner", "-loglevel", "error", "-y", "-i", str(self.root / img), "-vf", vf, "-q:v", "3", str(self.root / out)], 20) and (self.root / out).is_file():
                self.db.execute("UPDATE events SET bbox_image_path = ? WHERE id = ?", (out, eid))
                integrity.record("image", out)
                offsite.enqueue("vol", out, "event", 1)
        except Exception:  # noqa: BLE001 — un cadre manquant n'annule jamais l'événement
            log.exception("cadre de l'événement %s", eid)

    # --- clip -------------------------------------------------------------------------------------------------------------
    def _clip(self, cam: int, eid: int, pre: int, post: int) -> None:
        try:
            ev = self.db.one("SELECT started_at, ended_at FROM events WHERE id = ?", (eid,))
            if not ev or not volume_ready(str(self.root), self.require_mount):
                return
            start, end = from_db(ev["started_at"]), from_db(ev["ended_at"] or ev["started_at"])
            w0, w1 = start - timedelta(seconds=pre), end + timedelta(seconds=post)
            deadline = self.clock() + self.segment_s + 25
            while self.clock() < deadline:                       # le segment qui contient la fin n'est indexé qu'à sa fermeture
                files = self._sources(cam, w0, w1)
                if files and files[-1][1] >= w1 - timedelta(seconds=1.5):
                    break
                time.sleep(1)
            files = self._sources(cam, w0, w1)
            if not files:
                log.warning("événement %s : aucun média pour le clip", eid)
                return
            out = self._paths(cam, eid, start, ".mp4")
            if not self._ensure_dir(cam):
                return
            ok = media.build_mp4(files, w0, w1, self.root / out, self.ffmpeg, 120)
            if ok and (self.root / out).exists() and (self.root / out).stat().st_size > 0:
                self.db.execute("UPDATE events SET clip_path = ? WHERE id = ?", (out, eid))
                integrity.record("clip", out)
                offsite.enqueue("vol", out, "event", 1)
                self.stats["clips"] += 1
                # Secours : pas d'image prise à la détection → on l'extrait du clip (fichier local, sans go2rtc), à l'instant du début de l'événement
                if not self.db.one("SELECT image_path FROM events WHERE id = ?", (eid,))["image_path"]:
                    clip_start = max(0.0, (start - w0).total_seconds())
                    tmp = self.root / "ev" / f"cam{cam}" / f".tmp_{eid}.jpg"
                    if _run([self.ffmpeg, "-hide_banner", "-loglevel", "error", "-y", "-ss", f"{clip_start + 0.3:.2f}", "-i", str(self.root / out), "-frames:v", "1", "-q:v", "2", str(tmp)], 30) and tmp.is_file() and tmp.stat().st_size > 0:
                        if self._store_image(cam, eid, start, jpg=tmp.read_bytes()):
                            self.stats["images_from_clip"] += 1
                    tmp.unlink(missing_ok=True)
            else:
                (self.root / out).unlink(missing_ok=True)
        except Exception:  # noqa: BLE001
            log.exception("clip d'événement %s", eid)

    def _sources(self, cam: int, w0: datetime, w1: datetime) -> list[tuple[datetime, datetime, str]]:
        """(début, fin, chemin absolu) des fichiers qui couvrent [w0, w1] : segments enregistrés, sinon tampon glissant."""
        out = media.segments_for(self.db, self.root, cam, w0, w1)
        if out:
            return out
        return self.ring.files(cam, w0, w1) if self.ring else []
