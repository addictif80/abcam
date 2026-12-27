"""Intégrité des enregistrements : journal chaîné et signé, vérifiable à tout moment.

PRINCIPE. Chaque fichier produit (segment vidéo, clip d'événement, image) est empreint en SHA-256 dès sa création et inscrit dans `integrity_log`. Chaque ligne porte un
code HMAC-SHA256 qui couvre son contenu ET le code de la ligne précédente : retirer, modifier ou réordonner une ligne casse toute la suite. La clé est HORS BASE
(/etc/nvr/integrity.key) : modifier la base seule ne permet pas de forger la chaîne. Les suppressions légitimes (rétention, purge) sont inscrites aussi (« deleted ») :
un fichier qui disparaît sans trace est signalé.

CE QUE ÇA DÉTECTE : un fichier modifié (empreinte différente), un fichier supprimé sans passer par la purge, une ligne du journal modifiée / retirée / insérée.
CE QUE ÇA NE DÉTECTE PAS SEUL : quelqu'un qui possède la clé ET la base (il peut recalculer toute la chaîne). Le point d'ancrage HORS SITE (tête de chaîne jointe à chaque
sauvegarde, voir backup.py) comble ce trou : la chaîne locale doit toujours contenir la tête de la sauvegarde précédente.

JAMAIS BLOQUANT : aucune erreur d'ici ne doit gêner l'enregistrement (journalisée, comptée, jamais propagée).
"""
import hashlib
import hmac
import logging
import os
import threading
from datetime import datetime, timezone
from pathlib import Path

from .db import Db, to_db

log = logging.getLogger("nvr.integrity")
GENESIS = "0" * 64
KINDS = ("segment", "clip", "image")
_inst: "Integrity | None" = None


def install(i: "Integrity | None") -> None:
    global _inst
    _inst = i


def record(kind: str, rel: str) -> None:
    """Point d'entrée des autres modules : sans effet si l'intégrité n'est pas installée (clé absente)."""
    if _inst is not None:
        _inst.record(kind, rel)


def note_deleted(rel: str) -> None:
    if _inst is not None:
        _inst.note_deleted(rel)


def load_key(path: str) -> bytes | None:
    try:
        k = Path(path).read_text().strip()
        return bytes.fromhex(k) if len(k) >= 64 else None
    except (OSError, ValueError):
        return None


def sha256_file(p: Path, chunk: int = 1 << 20) -> str:
    h = hashlib.sha256()
    with p.open("rb") as f:
        while b := f.read(chunk):
            h.update(b)
    return h.hexdigest()


def mac_of(key: bytes, prev: str, kind: str, path: str, sha: str | None, size: int, created: str) -> str:
    msg = "|".join((prev, kind, path, sha or "-", str(int(size)), created)).encode()
    return hmac.new(key, msg, hashlib.sha256).hexdigest()


class Integrity:
    def __init__(self, db: Db, root: str, key: bytes):
        self.db, self.root, self.key = db, Path(root), key
        self.lock = threading.Lock()
        self.stats = {"recorded": 0, "errors": 0}

    # --- écriture -------------------------------------------------------------------------------------------------------------------------------------
    def _load_head(self) -> tuple[int, str]:
        r = self.db.one("SELECT id, mac FROM integrity_log ORDER BY id DESC LIMIT 1")
        return (int(r["id"]), r["mac"]) if r else (0, GENESIS)

    def _append(self, kind: str, rel: str, sha: str | None, size: int) -> None:
        """Ajoute une ligne à la chaîne. Plusieurs processus écrivent (nvr-core, la référence initiale) : un verrou de la base (GET_LOCK) sérialise les ajouts et la
        tête est relue sous verrou, sinon deux écrivains partiraient du même code précédent et la chaîne se bifurquerait."""
        with self.lock:
            locked = False
            try:
                if self.db.kind == "mysql":
                    locked = bool((self.db.one("SELECT GET_LOCK('nvr_integrity_chain', 30) AS l") or {}).get("l"))
                    if not locked:
                        raise RuntimeError("verrou de la chaîne indisponible")
                head = self._load_head()
                created = to_db(datetime.now(timezone.utc))
                mac = mac_of(self.key, head[1], kind, rel, sha, size, created)
                self.db.execute("INSERT INTO integrity_log (created_at, kind, path, sha256, size, prev_mac, mac) VALUES (?,?,?,?,?,?,?)", (created, kind, rel, sha, size, head[1], mac))
            finally:
                if locked:
                    self.db.one("SELECT RELEASE_LOCK('nvr_integrity_chain') AS l")

    def record(self, kind: str, rel: str) -> None:
        try:
            p = self.root / rel
            if kind not in KINDS or not p.is_file():
                return
            self._append(kind, rel, sha256_file(p), p.stat().st_size)
            self.stats["recorded"] += 1
        except Exception:  # noqa: BLE001 — l'intégrité ne bloque JAMAIS l'enregistrement
            self.stats["errors"] += 1
            log.exception("intégrité : inscription de %s", rel)

    def note_deleted(self, rel: str) -> None:
        """Suppression légitime (rétention, purge) : inscrite seulement si le fichier avait été journalisé."""
        try:
            if self.db.one("SELECT 1 AS x FROM integrity_log WHERE path = ? AND kind != 'deleted' LIMIT 1", (rel,)):
                self._append("deleted", rel, None, 0)
        except Exception:  # noqa: BLE001
            self.stats["errors"] += 1
            log.exception("intégrité : suppression de %s", rel)

    def baseline(self, limit: int | None = None) -> int:
        """Référence initiale : inscrit les fichiers existants non encore journalisés (installation sur un système déjà en service). Ce qui précède cette date n'est pas protégé."""
        n = 0
        known = {r["path"] for r in self.db.query("SELECT DISTINCT path FROM integrity_log WHERE kind != 'deleted'")}
        for sub, kind, pats in (("rec", "segment", ("*.mp4",)), ("ev", "image", ("*.jpg",)), ("ev", "clip", ("*.mp4",))):
            base = self.root / sub
            if not base.is_dir():
                continue
            for pat in pats:
                for p in sorted(base.rglob(pat)):
                    rel = str(p.relative_to(self.root))
                    if rel in known or (kind == "image" and p.name.endswith("_t.jpg")):
                        continue
                    if (limit is not None and n >= limit) or p.name.startswith("."):
                        return n
                    self.record(kind, rel)
                    known.add(rel)
                    n += 1
        return n

    # --- lecture / vérification -----------------------------------------------------------------------------------------------------------------------
    def head(self) -> dict:
        i, m = self._load_head()
        return {"id": i, "mac": m}

    def verify_chain(self, batch: int = 5000) -> dict:
        """Recalcule toute la chaîne. @return {ok, rows, break_at, reason}"""
        prev, last, rows = GENESIS, 0, 0
        while True:
            chunk = self.db.query("SELECT id, created_at, kind, path, sha256, size, prev_mac, mac FROM integrity_log WHERE id > ? ORDER BY id LIMIT ?", (last, batch))
            if not chunk:
                break
            for r in chunk:
                created = to_db(r["created_at"]) if not isinstance(r["created_at"], str) else r["created_at"]
                if r["prev_mac"] != prev:
                    return {"ok": False, "rows": rows, "break_at": int(r["id"]), "reason": "ligne retirée, insérée ou réordonnée"}
                want = mac_of(self.key, prev, r["kind"], r["path"], r["sha256"], int(r["size"]), created)
                if not hmac.compare_digest(want, r["mac"]):
                    return {"ok": False, "rows": rows, "break_at": int(r["id"]), "reason": "ligne modifiée"}
                prev, last, rows = r["mac"], int(r["id"]), rows + 1
        return {"ok": True, "rows": rows, "break_at": None, "reason": None}

    def contains_anchor(self, anchor: dict) -> bool:
        """La chaîne locale contient-elle la tête de l'ancre hors site (id + code identiques) ? Sinon : la base a été réécrite depuis la sauvegarde."""
        if not anchor or not anchor.get("id"):
            return True
        r = self.db.one("SELECT mac FROM integrity_log WHERE id = ?", (int(anchor["id"]),))
        return bool(r and hmac.compare_digest(str(r["mac"]), str(anchor.get("mac", ""))))

    def verify_files(self, sample: float = 1.0, only_paths: set | None = None, max_files: int | None = None, rng=None) -> dict:
        """Compare les fichiers du volume au journal. @return {checked, mismatched[], missing[], deleted_ok}
        `sample` (0–1) : part des fichiers relue (le contrôle complet de plusieurs To est long : on tourne sur un échantillon chaque jour)."""
        import random
        rng = rng or random.Random()
        live: dict[str, tuple[str, int]] = {}
        deleted: set[str] = set()
        for r in self.db.query("SELECT kind, path, sha256, size FROM integrity_log ORDER BY id"):
            if r["kind"] == "deleted":
                deleted.add(r["path"])
                live.pop(r["path"], None)
            else:
                live[r["path"]] = (r["sha256"], int(r["size"]))
                deleted.discard(r["path"])
        out = {"checked": 0, "mismatched": [], "missing": [], "tracked": len(live)}
        items = [(p, v) for p, v in live.items() if only_paths is None or p in only_paths]
        rng.shuffle(items)
        for rel, (sha, size) in items:
            if only_paths is None and sample < 1.0 and rng.random() > sample:
                continue
            if max_files is not None and out["checked"] >= max_files:
                break
            f = self.root / rel
            if not f.is_file():
                out["missing"].append(rel)
                continue
            out["checked"] += 1
            try:
                if f.stat().st_size != size or sha256_file(f) != sha:
                    out["mismatched"].append(rel)
            except OSError:
                out["missing"].append(rel)
        return out
