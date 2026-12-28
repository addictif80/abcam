"""Reconnaissance de visages 100 % LOCALE (OpenCV : détecteur YuNet + reconnaissance SFace, modèles ONNX à somme de contrôle figée, voir install.sh). Rien ne quitte la machine.

PRINCIPES (voir docs/VISAGES.md) :
  * Désactivée par défaut, activée caméra par caméra par un super-administrateur qui reconnaît l'avertissement RGPD (le visage est une donnée biométrique).
  * Elle ne tourne QUE sur les événements de mouvement (jamais en continu), sur des images dont les masques de confidentialité ont déjà été retirés.
  * Chaque visage est regroupé avec les visages semblables (« personne »). Une personne reste anonyme tant que vous ne l'avez pas nommée ; une personne jamais nommée est SUPPRIMÉE avec ses
    vignettes et ses passages au bout de `unnamed_days` jours (7 par défaut). Seuls les noms des personnes que vous avez nommées sont affichés ou envoyés.
  * Une personne nommée n'est reconnue que sur une ressemblance forte ET sans ambiguïté avec une autre ; dans le doute le visage reste anonyme (vous pouvez fusionner ensuite) : l'erreur
    « annoncer à tort un nom » est évitée au prix de quelques visages non reconnus.
  * L'enregistrement ne dépend JAMAIS d'ici : toute erreur est journalisée, jamais propagée, l'événement existe et est notifié de toute façon.
"""
import heapq
import itertools
import logging
import threading
import time
from dataclasses import dataclass, field
from datetime import datetime, timedelta, timezone
from pathlib import Path
from zoneinfo import ZoneInfo

import numpy as np

from .db import Db, to_db

log = logging.getLogger("nvr.faces")
SIM_SAME = 0.40            # ressemblance (cosinus) au-delà de laquelle deux visages sont regroupés dans une même personne ANONYME
SIM_NAMED = 0.45           # ressemblance exigée pour annoncer un NOM
MARGIN_NAMED = 0.05        # écart exigé avec la personne suivante la plus proche (sinon ambigu : pas de nom)
MIN_DET_SCORE = 0.85       # confiance minimale du détecteur
MIN_FACE_PX = 56           # plus petit côté du visage (pixels de l'image d'origine) en dessous duquel la reconnaissance n'est pas fiable
MIN_SHARP = 12.0           # netteté minimale (variance du laplacien du visage)
MAX_SAMPLES = 12           # images (et empreintes) conservées par personne
ATTEMPTS = (0.5, 2.5, 4.5)  # instants d'analyse après le début de l'événement (s)
QUEUE_MAX = 40
THUMB_PX = 160
WAIT_STATUS = ("pending", "done", "none", "skipped")


def _norm(v: np.ndarray) -> np.ndarray:
    v = np.asarray(v, dtype=np.float32).ravel()
    n = float(np.linalg.norm(v))
    return v / n if n > 0 else v


def emb_bytes(v: np.ndarray) -> bytes:
    return _norm(v).astype("<f4").tobytes()


def emb_from(b) -> np.ndarray:
    return np.frombuffer(bytes(b), dtype="<f4").copy()


@dataclass
class Face:
    box: tuple                 # x, y, w, h (pixels de l'image analysée)
    score: float
    emb: np.ndarray            # 128 valeurs normalisées
    thumb: bytes               # JPEG de la vignette
    sharp: float
    size: int


def cv_ok(timeout: int = 60) -> bool:
    """OpenCV s'importe-t-il correctement ? Essayé dans un PROCESSUS À PART : si l'import échoue ou plante (bibliothèque absente ou incompatible), nvr-core n'en souffre pas."""
    import subprocess
    import sys
    try:
        return subprocess.run([sys.executable, "-c", "import cv2, numpy; cv2.FaceDetectorYN, cv2.FaceRecognizerSF"], capture_output=True, timeout=timeout).returncode == 0
    except Exception:  # noqa: BLE001
        return False


class CvEngine:
    """Détection + extraction d'empreinte par OpenCV. `available()` est faux si OpenCV ou les modèles manquent : la fonction reste alors simplement inactive."""

    def __init__(self, model_dir: str):
        import cv2
        self.cv2 = cv2
        d = Path(model_dir)
        self.det_path, self.rec_path = d / "face_detection_yunet_2023mar.onnx", d / "face_recognition_sface_2021dec.onnx"
        if not (self.det_path.is_file() and self.rec_path.is_file()):
            raise FileNotFoundError("modèles de reconnaissance faciale absents")
        self.det = cv2.FaceDetectorYN.create(str(self.det_path), "", (320, 320), 0.8, 0.3, 20)
        self.rec = cv2.FaceRecognizerSF.create(str(self.rec_path), "")
        self.lock = threading.Lock()

    @staticmethod
    def decode(jpeg: bytes):
        import cv2
        return cv2.imdecode(np.frombuffer(jpeg, np.uint8), cv2.IMREAD_COLOR)

    def faces(self, img) -> list[Face]:
        cv2 = self.cv2
        h, w = img.shape[:2]
        scale = 1.0
        if max(h, w) > 1920:                                              # on borne le coût : détection sur une image réduite, extraction sur l'originale
            scale = 1920 / max(h, w)
        small = cv2.resize(img, None, fx=scale, fy=scale) if scale != 1.0 else img
        with self.lock:
            self.det.setInputSize((small.shape[1], small.shape[0]))
            _, rows = self.det.detect(small)
            out = []
            for r in (rows if rows is not None else []):
                r = np.array(r, dtype=np.float32)
                if scale != 1.0:
                    r[:14] = r[:14] / scale
                x, y, fw, fh = [int(round(v)) for v in r[:4]]
                score = float(r[14])
                if score < MIN_DET_SCORE or min(fw, fh) < MIN_FACE_PX:
                    continue
                x0, y0, x1, y1 = max(0, x), max(0, y), min(w, x + fw), min(h, y + fh)
                if x1 - x0 < 8 or y1 - y0 < 8:
                    continue
                crop = img[y0:y1, x0:x1]
                sharp = float(cv2.Laplacian(cv2.cvtColor(crop, cv2.COLOR_BGR2GRAY), cv2.CV_64F).var())
                try:
                    emb = _norm(self.rec.feature(self.rec.alignCrop(img, r)))
                except cv2.error:
                    continue
                px, py = int(fw * .3), int(fh * .3)
                pad = img[max(0, y - py):min(h, y + fh + py), max(0, x - px):min(w, x + fw + px)]
                k = THUMB_PX / max(pad.shape[:2])
                pad = cv2.resize(pad, None, fx=min(1.0, k), fy=min(1.0, k), interpolation=cv2.INTER_AREA)
                ok, buf = cv2.imencode(".jpg", pad, [cv2.IMWRITE_JPEG_QUALITY, 85])
                if ok:
                    out.append(Face((x, y, fw, fh), score, emb, buf.tobytes(), sharp, min(fw, fh)))
            return out


@dataclass(order=True)
class Job:
    at: float
    seq: int
    event_id: int = field(compare=False)
    camera_id: int = field(compare=False)
    started: float = field(compare=False)
    attempt: int = field(compare=False, default=0)
    named: bool = field(compare=False, default=False)
    found: int = field(compare=False, default=0)


class Faces:
    def __init__(self, db: Db, root: str, engine=None, grab=None, regions=None, clock=time.time, tz: str = "Europe/Paris"):
        self.db, self.root, self.engine, self.grab, self.regions, self.clock = db, Path(root), engine, grab, regions, clock
        self.tz = ZoneInfo(tz)
        self.enabled = False                       # interrupteur général
        self.cams: set[int] = set()                # caméras où elle est activée (et acceptée)
        self.unnamed_days = 7
        self.lock = threading.RLock()
        self.cache: list[dict] = []
        self.cache_sig = None
        self.heap: list[Job] = []
        self.cv = threading.Condition()
        self.seq = itertools.count()
        self.thread: threading.Thread | None = None
        self.stop_evt = threading.Event()
        self.stats = {"analysed": 0, "faces": 0, "dropped": 0, "errors": 0, "last_error": None}

    # --- configuration ---------------------------------------------------------------------------------------------------------------------------------
    def configure(self, enabled: bool, cams: set[int], unnamed_days: int = 7) -> None:
        self.enabled = bool(enabled and self.engine is not None)
        self.cams = set(cams) if self.enabled else set()
        self.unnamed_days = max(1, min(365, int(unnamed_days or 7)))
        # Le fil tourne même quand la fonction est éteinte : la CONSERVATION (suppression des inconnus au bout de N jours) ne dépend jamais de l'interrupteur.
        if not (self.thread and self.thread.is_alive()):
            self.stop_evt.clear()
            self.thread = threading.Thread(target=self._run, daemon=True, name="faces")
            self.thread.start()

    def active_for(self, cam: int) -> bool:
        return self.enabled and cam in self.cams

    def shutdown(self) -> None:
        self.stop_evt.set()
        with self.cv:
            self.cv.notify_all()

    # --- soumission ------------------------------------------------------------------------------------------------------------------------------------
    def submit(self, event_id: int, cam: int, started: float) -> None:
        """Appelé à la création d'un événement (jamais bloquant). Programme les analyses à +0,5 s, +2,5 s et +4,5 s."""
        if not self.active_for(cam):
            return
        with self.cv:
            if len(self.heap) >= QUEUE_MAX:
                self.stats["dropped"] += 1
                self._status(event_id, "skipped")
                return
            heapq.heappush(self.heap, Job(started + ATTEMPTS[0], next(self.seq), event_id, cam, started))
            self.cv.notify()

    def _status(self, event_id: int, status: str) -> None:
        try:
            self.db.execute("UPDATE events SET faces_status = ? WHERE id = ?", (status, event_id))
        except Exception:  # noqa: BLE001
            log.exception("état visages de l'événement")

    # --- fil de travail --------------------------------------------------------------------------------------------------------------------------------
    def _run(self) -> None:
        last_purge = 0.0
        while not self.stop_evt.is_set():
            with self.cv:
                while not self.heap and not self.stop_evt.is_set():
                    self.cv.wait(1.0)
                    if self.clock() - last_purge > 3600:
                        break
                if self.stop_evt.is_set():
                    return
                if not self.heap:
                    pass
            if self.clock() - last_purge > 3600:
                last_purge = self.clock()
                try:
                    self.purge()
                except Exception:  # noqa: BLE001
                    log.exception("conservation des visages")
            with self.cv:
                if not self.heap:
                    continue
                wait = self.heap[0].at - self.clock()
                if wait > 0:
                    self.cv.wait(min(wait, 1.0))
                    continue
                job = heapq.heappop(self.heap)
            try:
                self.step(job)
            except Exception as e:  # noqa: BLE001 — l'analyse ne doit jamais gêner l'enregistrement
                self.stats["errors"] += 1
                self.stats["last_error"] = type(e).__name__
                log.exception("analyse de visages")
                self._status(job.event_id, "skipped")

    def step(self, job: Job) -> None:
        """Une analyse (une image). Après la dernière, ou dès qu'une personne NOMMÉE est reconnue, l'événement reçoit son état final."""
        if not self.active_for(job.camera_id):
            self._status(job.event_id, "skipped")
            return
        jpeg = self.grab(job.camera_id) if self.grab else None
        found, named = (0, False)
        if jpeg:
            found, named = self.analyse(jpeg, job.camera_id, job.event_id)
        job.found += found
        job.named = job.named or named
        last = job.attempt >= len(ATTEMPTS) - 1
        if last or job.named:
            self._status(job.event_id, "done" if job.found else "none")
            return
        job.attempt += 1
        job.at = job.started + ATTEMPTS[job.attempt]
        with self.cv:
            heapq.heappush(self.heap, job)
            self.cv.notify()

    # --- analyse d'une image ---------------------------------------------------------------------------------------------------------------------------
    def analyse(self, jpeg: bytes, cam: int, event_id: int) -> tuple[int, bool]:
        """@return (nombre de visages enregistrés, une personne nommée a été reconnue)"""
        img = self.engine.decode(jpeg)
        if img is None:
            return 0, False
        zones, masks = (self.regions(cam) if self.regions else ([], []))
        if zones or masks:
            from .ai import blank_mask
            h, w = img.shape[:2]
            img[~blank_mask(w, h, zones, masks)] = 0                  # masques de confidentialité : ces zones ne sont JAMAIS analysées
        self.stats["analysed"] += 1
        n, named = 0, False
        seen: set[int] = set()
        for f in self.engine.faces(img):
            if f.sharp < MIN_SHARP:
                continue
            pid, sim, is_named = self.identify(f.emb)
            with self.lock:
                if pid is None:
                    pid = self._new_person(f.emb)
                if pid in seen:
                    continue                                        # même personne deux fois sur la même image (reflet) : un seul passage
                seen.add(pid)
                self._add_sample(pid, cam, event_id, f)
                self._sighting(pid, cam, event_id, sim)
            n += 1
            named = named or is_named
            self.stats["faces"] += 1
        return n, named

    # --- identification --------------------------------------------------------------------------------------------------------------------------------
    def _load(self) -> list[dict]:
        sig = self.db.one("SELECT COUNT(*) AS n, MAX(updated_at) AS u FROM persons")
        key = (sig["n"], str(sig["u"])) if sig else (0, None)
        if key == self.cache_sig:
            return self.cache
        persons = []
        samples: dict[int, list] = {}
        for s in self.db.query("SELECT person_id, embedding FROM face_samples"):
            samples.setdefault(int(s["person_id"]), []).append(emb_from(s["embedding"]))
        for p in self.db.query("SELECT id, name, centroid FROM persons"):
            persons.append({"id": int(p["id"]), "named": bool(p["name"]), "centroid": emb_from(p["centroid"]), "samples": samples.get(int(p["id"]), [])})
        self.cache, self.cache_sig = persons, key
        return persons

    def identify(self, emb: np.ndarray) -> tuple[int | None, float, bool]:
        """@return (identifiant de personne, ressemblance, nom annonçable) ; (None, …) = aucun regroupement possible : nouvelle personne anonyme."""
        with self.lock:
            scored = []
            for p in self._load():
                sims = [float(emb @ p["centroid"])] + [float(emb @ s) for s in p["samples"]]
                scored.append((max(sims), p))
            scored.sort(key=lambda t: t[0], reverse=True)
        if not scored:
            return None, 0.0, False
        best, p = scored[0]
        second = scored[1][0] if len(scored) > 1 else -1.0
        if p["named"]:
            if best >= SIM_NAMED and best - second >= MARGIN_NAMED:
                return p["id"], best, True
            return None, best, False                              # ressemblance faible ou ambiguë : visage anonyme (à fusionner à la main si c'est bien elle)
        if best >= SIM_SAME and (best - second >= 0.0):
            return p["id"], best, False
        return None, best, False

    # --- écriture --------------------------------------------------------------------------------------------------------------------------------------
    def _now(self) -> datetime:
        return datetime.fromtimestamp(self.clock(), timezone.utc)

    def _new_person(self, emb: np.ndarray) -> int:
        now = to_db(self._now())
        pid = self.db.execute("INSERT INTO persons (name, first_seen_at, last_seen_at, centroid, created_at, updated_at) VALUES (NULL,?,?,?,?,?)", (now, now, emb_bytes(emb), now, now))
        self.cache_sig = None
        return int(pid)

    def _thumb_rel(self, pid: int, sid: int) -> str:
        return f"faces/p{pid}/{sid}.jpg"

    def _add_sample(self, pid: int, cam: int, event_id: int, f: Face) -> None:
        now = to_db(self._now())
        quality = float(min(f.size / 200.0, 1.0) * 0.5 + min(f.sharp / 200.0, 1.0) * 0.3 + f.score * 0.2)
        rows = self.db.query("SELECT id, quality, path FROM face_samples WHERE person_id = ? ORDER BY quality", (pid,))
        if len(rows) >= MAX_SAMPLES:
            if quality <= float(rows[0]["quality"]):
                self._recompute(pid)
                return                                              # moins bonne que tout ce qu'on a déjà : inutile de la garder
            self._drop_sample(rows[0])
        sid = self.db.execute("INSERT INTO face_samples (person_id, camera_id, event_id, embedding, quality, path, created_at) VALUES (?,?,?,?,?,?,?)",
                              (pid, cam, event_id, emb_bytes(f.emb), quality, "", now))
        rel = self._thumb_rel(pid, int(sid))
        try:
            p = self.root / rel
            p.parent.mkdir(parents=True, exist_ok=True)
            p.write_bytes(f.thumb)
            self.db.execute("UPDATE face_samples SET path = ? WHERE id = ?", (rel, sid))
        except OSError as e:
            log.warning("vignette de visage non écrite : %s", e)
        self._recompute(pid)

    def _drop_sample(self, row) -> None:
        self.db.execute("DELETE FROM face_samples WHERE id = ?", (row["id"],))
        self._unlink(row["path"])

    def _unlink(self, rel: str | None) -> None:
        if not rel or ".." in rel.split("/") or not rel.startswith("faces/"):
            return
        try:
            (self.root / rel).unlink()
        except FileNotFoundError:
            pass
        except OSError as e:
            log.warning("vignette non supprimée %s : %s", rel, e)

    def _recompute(self, pid: int) -> None:
        embs = [emb_from(r["embedding"]) for r in self.db.query("SELECT embedding FROM face_samples WHERE person_id = ?", (pid,))]
        now = to_db(self._now())
        if embs:
            self.db.execute("UPDATE persons SET centroid = ?, last_seen_at = ?, updated_at = ? WHERE id = ?", (emb_bytes(np.mean(embs, axis=0)), now, now, pid))
        self.cache_sig = None

    def _sighting(self, pid: int, cam: int, event_id: int, sim: float) -> None:
        if self.db.one("SELECT 1 AS x FROM face_sightings WHERE person_id = ? AND event_id = ?", (pid, event_id)):
            return
        self.db.execute("INSERT INTO face_sightings (person_id, event_id, camera_id, seen_at, score) VALUES (?,?,?,?,?)", (pid, event_id, cam, to_db(self._now()), float(sim)))

    # --- comptage --------------------------------------------------------------------------------------------------------------------------------------
    def day_bounds(self, at: datetime | None = None) -> tuple[str, str]:
        """Début et fin (UTC, au format de la base) du jour LOCAL (Europe/Paris) qui contient `at`."""
        loc = (at or self._now()).astimezone(self.tz)
        start = loc.replace(hour=0, minute=0, second=0, microsecond=0)
        return to_db(start.astimezone(timezone.utc)), to_db((start + timedelta(days=1)).astimezone(timezone.utc))

    def counts(self, pid: int) -> dict:
        a, b = self.day_bounds()
        total = self.db.one("SELECT COUNT(*) AS n FROM face_sightings WHERE person_id = ?", (pid,))["n"]
        today = self.db.one("SELECT COUNT(*) AS n FROM face_sightings WHERE person_id = ? AND seen_at >= ? AND seen_at < ?", (pid, a, b))["n"]
        return {"total": int(total), "today": int(today)}

    # --- actions demandées par les administrateurs -----------------------------------------------------------------------------------------------------
    def delete_person(self, pid: int) -> bool:
        """Efface TOUT ce qui concerne cette personne : empreintes, vignettes, passages."""
        with self.lock:
            rows = self.db.query("SELECT path FROM face_samples WHERE person_id = ?", (pid,))
            for r in rows:
                self._unlink(r["path"])
            try:
                d = self.root / "faces" / f"p{pid}"
                if d.is_dir():
                    for f in d.iterdir():
                        f.unlink()
                    d.rmdir()
            except OSError:
                pass
            self.db.execute("DELETE FROM face_sightings WHERE person_id = ?", (pid,))
            self.db.execute("DELETE FROM face_samples WHERE person_id = ?", (pid,))
            self.db.execute("DELETE FROM persons WHERE id = ?", (pid,))
            self.cache_sig = None
        return True

    def delete_all(self) -> int:
        with self.lock:
            ids = [int(r["id"]) for r in self.db.query("SELECT id FROM persons")]
            for pid in ids:
                self.delete_person(pid)
            return len(ids)

    def merge(self, src: int, dst: int) -> bool:
        """Fusionne `src` dans `dst` (même personne). Les passages en double (même événement) ne sont comptés qu'une fois."""
        if src == dst:
            return False
        with self.lock:
            if not (self.db.one("SELECT 1 AS x FROM persons WHERE id = ?", (src,)) and self.db.one("SELECT 1 AS x FROM persons WHERE id = ?", (dst,))):
                return False
            for s in self.db.query("SELECT id, path FROM face_samples WHERE person_id = ?", (src,)):
                rel = self._thumb_rel(dst, int(s["id"]))
                try:
                    old, new = self.root / s["path"], self.root / rel
                    new.parent.mkdir(parents=True, exist_ok=True)
                    if old.is_file():
                        old.replace(new)
                    self.db.execute("UPDATE face_samples SET person_id = ?, path = ? WHERE id = ?", (dst, rel, s["id"]))
                except OSError:
                    self.db.execute("UPDATE face_samples SET person_id = ? WHERE id = ?", (dst, s["id"]))
            for g in self.db.query("SELECT id, event_id FROM face_sightings WHERE person_id = ?", (src,)):
                if self.db.one("SELECT 1 AS x FROM face_sightings WHERE person_id = ? AND event_id = ?", (dst, g["event_id"])):
                    self.db.execute("DELETE FROM face_sightings WHERE id = ?", (g["id"],))
                else:
                    self.db.execute("UPDATE face_sightings SET person_id = ? WHERE id = ?", (dst, g["id"]))
            first = self.db.one("SELECT MIN(first_seen_at) AS f FROM persons WHERE id IN (?,?)", (src, dst))["f"]
            self.db.execute("UPDATE persons SET first_seen_at = ? WHERE id = ?", (first, dst))
            self.db.execute("DELETE FROM persons WHERE id = ?", (src,))
            try:
                d = self.root / "faces" / f"p{src}"
                if d.is_dir():
                    d.rmdir()
            except OSError:
                pass
            self._recompute(dst)
        return True

    def split(self, sample_id: int) -> int | None:
        """« Ce n'est pas cette personne » : l'image (et le passage correspondant) devient une nouvelle personne anonyme."""
        with self.lock:
            s = self.db.one("SELECT id, person_id, camera_id, event_id, embedding, path FROM face_samples WHERE id = ?", (sample_id,))
            if not s:
                return None
            old = int(s["person_id"])
            emb = emb_from(s["embedding"])
            new = self._new_person(emb)
            rel = self._thumb_rel(new, int(s["id"]))
            try:
                src, dst = self.root / s["path"], self.root / rel
                dst.parent.mkdir(parents=True, exist_ok=True)
                if src.is_file():
                    src.replace(dst)
            except OSError:
                rel = s["path"]
            self.db.execute("UPDATE face_samples SET person_id = ?, path = ? WHERE id = ?", (new, rel, s["id"]))
            if s["event_id"]:
                others = self.db.one("SELECT COUNT(*) AS n FROM face_samples WHERE person_id = ? AND event_id = ?", (old, s["event_id"]))["n"]
                if not others:
                    self.db.execute("UPDATE face_sightings SET person_id = ? WHERE person_id = ? AND event_id = ?", (new, old, s["event_id"]))
                else:
                    self.db.execute("INSERT INTO face_sightings (person_id, event_id, camera_id, seen_at, score) VALUES (?,?,?,?,?)", (new, s["event_id"], s["camera_id"], to_db(self._now()), 0.0))
            self._recompute(new)
            if self.db.one("SELECT COUNT(*) AS n FROM face_samples WHERE person_id = ?", (old,))["n"]:
                self._recompute(old)
            else:
                self.delete_person(old)
            return new

    # --- conservation ----------------------------------------------------------------------------------------------------------------------------------
    def purge(self) -> dict:
        """Supprime les personnes JAMAIS NOMMÉES vues pour la dernière fois il y a plus de `unnamed_days` jours, et les passages de plus d'un an."""
        cutoff = to_db(self._now() - timedelta(days=self.unnamed_days))
        n = 0
        for r in self.db.query("SELECT id FROM persons WHERE name IS NULL AND last_seen_at < ?", (cutoff,)):
            self.delete_person(int(r["id"]))
            n += 1
        old = to_db(self._now() - timedelta(days=365))
        self.db.execute("DELETE FROM face_sightings WHERE seen_at < ?", (old,))
        return {"persons": n}

    def status(self) -> dict:
        return {"engine": self.engine is not None, "enabled": self.enabled, "cameras": sorted(self.cams), "queue": len(self.heap), "unnamed_days": self.unnamed_days, **self.stats,
                "persons": int(self.db.one("SELECT COUNT(*) AS n FROM persons")["n"]), "named": int(self.db.one("SELECT COUNT(*) AS n FROM persons WHERE name IS NOT NULL")["n"])}
