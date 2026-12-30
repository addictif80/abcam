"""Enregistrement « sur événement » : la caméra n'écrit rien sur le disque tant qu'il ne se passe rien. Le tampon glissant (2 s, en mémoire) contient
l'avant ; à chaque détection on COPIE sur le disque, comme de vrais segments de la chronologie, les fichiers du tampon de [début − avant] jusqu'à
[fin + après]. Un événement long est donc conservé en entier (copie au fil de l'eau, toutes les 5 s) même s'il dépasse la taille du tampon.
Vidéo non réencodée : ce sont les mêmes fichiers que ceux du tampon."""
import logging
import shutil
import time
from datetime import datetime, timedelta, timezone
from pathlib import Path

from . import integrity
from .db import Db, to_db
from .storage import volume_ready

log = logging.getLogger("nvr.eventrec")
FAR = datetime(2100, 1, 1, tzinfo=timezone.utc)


class EventRecorder:
    def __init__(self, db: Db, root: str, require_mount: bool, ring, mode_of, can_write=lambda: True, clock=time.time):
        self.db, self.root, self.require_mount, self.ring = db, Path(root), require_mount, ring
        self.mode_of, self.can_write, self.clock = mode_of, can_write, clock
        self.state: dict[int, dict] = {}              # caméra -> {"from": datetime, "until": datetime | None, "done": set[str]}
        self.stats = {"segments": 0, "errors": 0}
        self.last_error: str | None = None

    # --- appelés par EventManager --------------------------------------------------------------------------------------
    def on_start(self, cam: int, at: float, pre_s: int) -> None:
        if self.mode_of(cam) != "event" or not self.ring:
            return
        frm = datetime.fromtimestamp(at, timezone.utc) - timedelta(seconds=pre_s)
        st = self.state.get(cam)
        if st:                                         # un événement qui reprend pendant le « après » du précédent : même séquence
            st["until"] = None
            st["from"] = min(st["from"], frm)
        else:
            self.state[cam] = {"from": frm, "until": None, "done": set()}

    def on_end(self, cam: int, at: float, post_s: int) -> None:
        st = self.state.get(cam)
        if st:
            st["until"] = datetime.fromtimestamp(at, timezone.utc) + timedelta(seconds=post_s)

    # --- boucle (rappel de supervision, toutes les 5 s) ----------------------------------------------------------------
    def step(self) -> None:
        now = datetime.fromtimestamp(self.clock(), timezone.utc)
        for cam in list(self.state):
            st = self.state[cam]
            finished = st["until"] is not None and now > st["until"] + timedelta(seconds=6)       # laisse fermer le dernier fichier du tampon
            self._flush(cam, st)
            if finished:
                self.state.pop(cam, None)

    def _flush(self, cam: int, st: dict) -> None:
        if not (volume_ready(str(self.root), self.require_mount) and self.can_write()):
            return                                      # volume absent ou disque plein : rien n'est écrit (le tampon continue de tourner)
        w1 = st["until"] if st["until"] else FAR
        for s, e, path in self.ring.files(cam, st["from"], w1):
            name = Path(path).name
            if name in st["done"]:
                continue
            try:
                self._persist(cam, s, e, path, name)
                st["done"].add(name)
            except OSError as ex:
                self.stats["errors"] += 1
                self.last_error = f"copie du tampon impossible ({ex.strerror or type(ex).__name__})"
                log.error("événement : %s", self.last_error)

    def _persist(self, cam: int, s: datetime, e: datetime, path: str, name: str) -> None:
        rel = f"rec/cam{cam}/{name}"
        dest = self.root / rel
        if not self.db.one("SELECT id FROM segments WHERE path = ?", (rel,)):
            if not dest.exists():
                dest.parent.mkdir(parents=True, exist_ok=True)
                tmp = dest.with_suffix(".part")
                shutil.copyfile(path, tmp)
                tmp.replace(dest)
            if dest.stat().st_size == 0:
                dest.unlink(missing_ok=True)
                return
            self.db.execute("INSERT INTO segments (camera_id, start_at, end_at, path, size, has_audio, locked) VALUES (?,?,?,?,?,?,0)",
                            (cam, to_db(s), to_db(e), rel, dest.stat().st_size, 1 if getattr(self.ring, "audio", {}).get(cam) else 0))
            integrity.record("segment", rel)
            self.stats["segments"] += 1
