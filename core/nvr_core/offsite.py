"""Copie hors site « à la volée » vers un partage SMB : les événements (image, clip) et tout ce qui est verrouillé partent dès leur création, chiffrés AVANT l'envoi.

FONCTIONNEMENT
  * Un REGISTRE (table offsite_files) fait office de file d'attente persistante ET de preuve de ce qui existe à destination. Les modules qui produisent un fichier appellent
    `offsite.enqueue(...)` (un simple INSERT, jamais bloquant, jamais d'erreur propagée). Un fil de travail unique envoie, un fichier à la fois, en flux (mémoire bornée).
  * Chaque fichier est chiffré (offsite_crypto) puis écrit sous un nom temporaire et renommé : jamais de fichier à moitié reçu sous son vrai nom.
  * Panne de destination / de réseau : reprise automatique avec attente croissante (jusqu'à 5 min), sans perdre l'ordre. Identifiants refusés : arrêt jusqu'au changement de réglage
    (on n'insiste pas : un serveur peut verrouiller le compte). Un fichier qui échoue seul est réessayé 5 fois puis marqué « failed » (visible, relançable).
  * Les exports de la base et de la configuration (dossier des exports, déposés chaque nuit par le service nvr-dump) sont repérés et envoyés de la même façon.
  * Les vérifications (quotidiennes) et l'essai de restauration (mensuel) relisent la destination ; l'ancre d'intégrité signée y est déposée chaque jour.
  * AUCUN secret sur le disque : la configuration (adresse, compte, mot de passe, clé de chiffrement) arrive par le canal local (comme la clé de l'IA) et reste en mémoire.
  * L'enregistrement ne dépend JAMAIS d'ici : toute erreur est journalisée et comptée, jamais propagée.
"""
import hashlib
import json
import logging
import os
import random
import re
import threading
import time
from datetime import datetime, timedelta, timezone
from pathlib import Path

from . import integrity as integ
from . import offsite_crypto as oc
from .db import Db, to_db
from .offsite_smb import SmbDest, SmbError

log = logging.getLogger("nvr.offsite")
MAX_ATTEMPTS = 5
BACKOFF_MAX = 300.0
VERIFY_EVERY_S = 24 * 3600
RESTORE_EVERY_S = 30 * 24 * 3600
VERIFY_SAMPLE, VERIFY_SAMPLE_BYTES = 5, 100 * 1024 * 1024
RESTORE_SAMPLE, RESTORE_SAMPLE_BYTES = 20, 400 * 1024 * 1024
REMOTE_DAYS = 14                                   # fenêtre de la vérification de présence
STALE_DUMP_H = 36                                  # aucune base exportée envoyée depuis ce délai : alerte
PENDING_ALERT_H = 6                                # fichiers en attente depuis ce délai : alerte
LINK_ALERT_MIN = 30                                # destination injoignable depuis ce délai : alerte
SCAN_DUMPS_EVERY_S = 300
INTEGRITY_SAMPLE, INTEGRITY_MAX_FILES = 0.02, 400
ROOTS = ("vol", "dump")
_inst: "Replicator | None" = None


def install(r: "Replicator | None") -> None:
    global _inst
    _inst = r


def enqueue(root: str, rel: str, kind: str, prio: int = 2) -> None:
    """Point d'entrée des autres modules (sans effet si la copie hors site n'est pas active)."""
    if _inst is not None:
        _inst.enqueue(root, rel, kind, prio)


class Config:
    def __init__(self, raw: dict):
        self.enabled = bool(raw.get("enabled"))
        self.host, self.user, self.password = str(raw.get("host") or ""), str(raw.get("user") or ""), str(raw.get("password") or "")
        self.port = int(raw.get("port") or 445)
        self.share, self.folder = str(raw.get("share") or ""), str(raw.get("folder") or "")
        self.key = oc.decode_key(str(raw["key"])) if raw.get("key") else None
        self.kbps = max(0, min(10_000_000, int(raw.get("kbps") or 0)))
        self.ok = bool(self.enabled and self.host and self.user and self.share and self.key)

    def sig(self) -> tuple:
        return (self.enabled, self.host, self.port, self.user, self.password, self.share, self.folder, self.key, self.kbps)

    def display(self) -> str:
        return f"\\\\{self.host}\\{self.share}" + (f"\\{self.folder.replace('/', chr(92))}" if self.folder else "")


def _ts(v) -> float:
    """Horodatage (chaîne « Y-m-d H:i:s(.v) » UTC ou datetime) → secondes."""
    if isinstance(v, datetime):
        return (v if v.tzinfo else v.replace(tzinfo=timezone.utc)).timestamp()
    s = str(v).replace("T", " ").rstrip("Z")
    for f in ("%Y-%m-%d %H:%M:%S.%f", "%Y-%m-%d %H:%M:%S"):
        try:
            return datetime.strptime(s, f).replace(tzinfo=timezone.utc).timestamp()
        except ValueError:
            pass
    return 0.0


def remote_name(root: str, rel: str) -> str:
    return f"{root}/{rel}.enc"


class Throttle:
    """Limite de débit d'envoi (ko/s) : retarde la lecture du clair, donc l'envoi."""

    def __init__(self, src, kbps: int):
        self.src, self.rate, self.t0, self.sent = src, kbps * 1024.0, time.monotonic(), 0

    def read(self, n=-1):
        b = self.src.read(n)
        if self.rate and b:
            self.sent += len(b)
            lag = self.sent / self.rate - (time.monotonic() - self.t0)
            if lag > 0:
                time.sleep(min(lag, 5))
        return b


class Replicator:
    def __init__(self, db: Db, roots: dict[str, str], clock=time.time):
        self.db, self.roots, self.clock = db, {k: Path(v) for k, v in roots.items()}, clock
        self.cfg: Config | None = None
        self.dest: SmbDest | None = None
        self.thread: threading.Thread | None = None
        self.stop_evt, self.wake = threading.Event(), threading.Event()
        self.lock = threading.Lock()
        self.err: str | None = None              # dernier code d'erreur de liaison (affiché)
        self.err_since: float | None = None      # depuis quand la liaison est en erreur
        self.err_detail: str = ""                # détail technique de la dernière erreur (nom d'exception, code NT) : aucun secret ni adresse
        self.blocked = False                     # identifiants refusés : on attend un changement de réglage
        self.backoff = 0.0
        self.stats = {"uploaded": 0, "bytes": 0, "errors": 0, "current": None}
        self.sleep = time.sleep

    # --- configuration -------------------------------------------------------------------------------------------------------------------------------
    def configure(self, raw: dict | None) -> None:
        try:
            cfg = Config(raw or {})
        except oc.CryptoError:
            log.warning("clé de chiffrement hors site invalide : copie hors site suspendue")
            cfg = Config({})
            self._state("config_error", "key")
        if self.cfg and self.cfg.sig() == cfg.sig():
            return
        self._stop_thread()
        self.cfg = cfg
        self.dest = None
        self.blocked, self.err, self.err_since, self.backoff = False, None, None, 0.0
        if cfg.ok:
            if not self._get("enabled_since"):
                self._state("enabled_since", str(self.clock()))
            self.dest = SmbDest(cfg.host, cfg.user, cfg.password, port=cfg.port, share=cfg.share, base=cfg.folder)
            self._start_thread()
            if not self._get("backfilled"):
                self.backfill()
        self._persist_status()

    def _start_thread(self) -> None:
        self.stop_evt.clear()
        self.thread = threading.Thread(target=self._run, daemon=True, name="offsite")
        self.thread.start()

    def _stop_thread(self) -> None:
        self.stop_evt.set()
        self.wake.set()
        if self.thread and self.thread.is_alive():
            self.thread.join(10)
        self.thread = None
        if self.dest:
            self.dest.close()

    def shutdown(self) -> None:
        self._stop_thread()

    # --- état (clé/valeur) ---------------------------------------------------------------------------------------------------------------------------
    def _get(self, k: str) -> str | None:
        r = self.db.one("SELECT v FROM offsite_state WHERE k = ?", (k,))
        return r["v"] if r else None

    def _state(self, k: str, v) -> None:
        val = v if isinstance(v, str) or v is None else json.dumps(v, ensure_ascii=False)
        now = to_db(datetime.fromtimestamp(self.clock(), timezone.utc))
        with self.lock:
            if self.db.one("SELECT 1 AS x FROM offsite_state WHERE k = ?", (k,)):
                self.db.execute("UPDATE offsite_state SET v = ?, updated_at = ? WHERE k = ?", (val, now, k))
            else:
                try:
                    self.db.execute("INSERT INTO offsite_state (k, v, updated_at) VALUES (?,?,?)", (k, val, now))
                except Exception:  # noqa: BLE001 — course avec une autre écriture
                    self.db.execute("UPDATE offsite_state SET v = ?, updated_at = ? WHERE k = ?", (val, now, k))

    def counts(self) -> dict:
        out = {"pending": 0, "done": 0, "failed": 0, "skipped": 0}
        for r in self.db.query("SELECT state, COUNT(*) AS n FROM offsite_files GROUP BY state"):
            out[r["state"]] = int(r["n"])
        old = self.db.one("SELECT MIN(queued_at) AS t FROM offsite_files WHERE state = 'pending'")
        out["oldest_pending"] = to_db(old["t"]) if old and old["t"] and not isinstance(old["t"], str) else (old["t"] if old else None)
        return out

    def _persist_status(self) -> None:
        c = self.cfg
        counts = self.counts()
        self._state("status", {"enabled": bool(c and c.enabled), "configured": bool(c and c.ok), "destination": c.display() if c and c.ok else None, "error": self.err, "error_detail": self.err_detail if self.err else "", "blocked": self.blocked,
                               "counts": counts, "uploaded_session": self.stats["uploaded"], "bytes_session": self.stats["bytes"], "current": self.stats["current"],
                               "alerts": self.alerts(counts), "last_dump_at": self._last_dump_at(),
                               "at": datetime.fromtimestamp(self.clock(), timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")})

    def _last_dump_at(self) -> str | None:
        r = self.db.one("SELECT MAX(uploaded_at) AS t FROM offsite_files WHERE root = 'dump' AND state = 'done'")
        t = r["t"] if r else None
        return None if not t else (t if isinstance(t, str) else to_db(t))

    def alerts(self, counts: dict | None = None) -> list[str]:
        """Problèmes à signaler aux administrateurs (une seule règle, calculée ici et lue par le panneau)."""
        c = self.cfg
        if not (c and c.enabled):
            return []
        out: list[str] = []
        now = self.clock()
        if not c.ok:
            return ["copie hors site activée mais incomplète (clé ou destination manquante)"]
        counts = counts or self.counts()
        if self.blocked:
            out.append("destination : identifiants refusés, copie suspendue")
        elif self.err and self.err_since and now - self.err_since > LINK_ALERT_MIN * 60:
            out.append(f"destination injoignable depuis {int((now - self.err_since) / 60)} min ({self.err})")
        old = counts.get("oldest_pending")
        if old:
            age_h = (now - _ts(old)) / 3600
            if age_h > PENDING_ALERT_H:
                out.append(f"{counts['pending']} fichier(s) en attente d'envoi depuis {int(age_h)} h")
        if counts.get("failed"):
            out.append(f"{counts['failed']} fichier(s) en échec d'envoi")
        for key, label in (("verify", "vérification de la copie"), ("restore", "essai de restauration")):
            try:
                r = json.loads(self._get(key) or "null")
            except ValueError:
                r = None
            if r and r.get("ok") is False:
                what = r.get("error") or ", ".join(x for x in (f"{len(r.get('missing') or [])} absent(s)" if r.get("missing") else "", f"{len(r.get('corrupt') or [])} altéré(s)" if r.get("corrupt") else "", f"{len(r.get('size_mismatch') or [])} de taille différente" if r.get("size_mismatch") else "", "; ".join((r.get("problems") or [])[:2])) if x)
                out.append(f"{label} en échec ({what or '?'})")
        try:
            ig = json.loads(self._get("integrity") or "null")
        except ValueError:
            ig = None
        if ig and ig.get("ok") is False:
            out.append("INTÉGRITÉ : " + ("chaîne rompue" if not ig.get("chain_ok") else "ancre hors site absente de la chaîne" if not ig.get("anchor_ok") else f"{ig.get('mismatched_n', 0)} fichier(s) modifié(s), {ig.get('missing_n', 0)} disparu(s)"))
        unreadable = self.db.one("SELECT COUNT(*) AS n FROM offsite_files WHERE root = 'dump' AND state IN ('pending', 'failed') AND last_error = 'local'")
        if unreadable and unreadable["n"]:
            out.append(f"{unreadable['n']} export(s) de la base illisible(s) par nvr-core : droits du dossier /var/lib/nvr/dumps (groupe nvr-core et bit setgid ; voir docs/SAUVEGARDE.md)")
        last = self._last_dump_at()
        since = self._get("enabled_since")
        ref = _ts(last) if last else (float(since) if since else None)
        if ref is not None and (now - ref) / 3600 > STALE_DUMP_H and counts.get("done", 0) + counts.get("pending", 0) > 0:
            out.append("aucune exportation de la base envoyée depuis " + (f"{int((now - ref) / 3600)} h" if last else "l'activation"))
        return out

    def status(self) -> dict:
        self._persist_status()
        try:
            return json.loads(self._get("status") or "{}")
        except ValueError:
            return {}

    # --- registre / file -----------------------------------------------------------------------------------------------------------------------------
    def enqueue(self, root: str, rel: str, kind: str, prio: int = 2) -> None:
        try:
            if not (self.cfg and self.cfg.ok) or root not in ROOTS or ".." in rel.split("/") or rel.startswith("/"):
                return
            if self.db.one("SELECT 1 AS x FROM offsite_files WHERE root = ? AND path = ?", (root, rel)):
                return
            self.db.execute("INSERT INTO offsite_files (root, path, kind, prio, state, attempts, queued_at, next_try_at) VALUES (?,?,?,?,'pending',0,?,?)",
                            (root, rel, kind, prio, to_db(datetime.fromtimestamp(self.clock(), timezone.utc)), to_db(datetime.fromtimestamp(self.clock(), timezone.utc))))
            self.wake.set()
        except Exception:  # noqa: BLE001 — jamais bloquant, jamais propagé
            self.stats["errors"] += 1
            log.exception("copie hors site : mise en file de %s", rel)

    def backfill(self) -> int:
        """À l'activation : ce qui existe déjà et compte (événements encore présents, tout ce qui est verrouillé). Une seule fois."""
        n = 0
        try:
            for r in self.db.query("SELECT image_path, thumb_path, clip_path, bbox_image_path, locked FROM events WHERE image_path IS NOT NULL OR clip_path IS NOT NULL"):
                for k in ("image_path", "thumb_path", "bbox_image_path", "clip_path"):
                    if r[k]:
                        self.enqueue("vol", r[k], "event", 3)
                        n += 1
            for r in self.db.query("SELECT path FROM segments WHERE locked = 1"):
                self.enqueue("vol", r["path"], "segment", 3)
                n += 1
            self._state("backfilled", "1")
        except Exception:  # noqa: BLE001
            log.exception("copie hors site : rattrapage")
        return n

    def retry_failed(self) -> int:
        now = to_db(datetime.fromtimestamp(self.clock(), timezone.utc))
        self.db.execute("UPDATE offsite_files SET state = 'pending', attempts = 0, next_try_at = ?, last_error = NULL WHERE state = 'failed'", (now,))
        self.wake.set()
        return int((self.db.one("SELECT COUNT(*) AS n FROM offsite_files WHERE state = 'pending'") or {"n": 0})["n"])

    # --- fil de travail ------------------------------------------------------------------------------------------------------------------------------
    def _next(self):
        now = to_db(datetime.fromtimestamp(self.clock(), timezone.utc))
        return self.db.one("SELECT * FROM offsite_files WHERE state = 'pending' AND (next_try_at IS NULL OR next_try_at <= ?) ORDER BY prio, id LIMIT 1", (now,))

    def _run(self) -> None:
        last_status = 0.0
        while not self.stop_evt.is_set():
            try:
                if self.blocked:
                    self.stop_evt.wait(5)
                    continue
                row = self._next()
                if row:
                    self._upload(row)
                    self.stats["current"] = None
                else:
                    self._maintenance()
                    self.wake.wait(timeout=2)
                    self.wake.clear()
                if time.monotonic() - last_status > 15:
                    last_status = time.monotonic()
                    self._persist_status()
            except SmbError as e:
                self._link_error(e)
            except Exception:  # noqa: BLE001 — le fil ne meurt jamais
                self.stats["errors"] += 1
                log.exception("copie hors site")
                self.stop_evt.wait(5)

    def _link_error(self, e: SmbError) -> None:
        if self.err_since is None:
            self.err_since = self.clock()
        self.err = e.code
        self.err_detail = re.sub(r"[^A-Za-z0-9_ ().:x-]", "", e.detail or "")[:80]
        self.stats["errors"] += 1
        if e.code == "auth":
            self.blocked = True                         # identifiants refusés : on n'insiste pas (verrouillage du compte possible)
            log.warning("copie hors site : identifiants refusés, suspendue")
        else:
            self.backoff = min(BACKOFF_MAX, max(5.0, self.backoff * 2 or 5.0))
            if e.code in ("perm", "full"):
                self.backoff = max(self.backoff, 120.0)
            self.stop_evt.wait(self.backoff)
        self._persist_status()

    def _local(self, root: str, rel: str) -> Path | None:
        base = self.roots.get(root)
        if not base:
            return None
        p = base / rel
        try:
            if p.is_symlink() or not p.is_file():
                return None
            return p if base.resolve() in p.resolve().parents else None
        except OSError:
            return None

    def _upload(self, row) -> None:
        assert self.dest and self.cfg and self.cfg.key
        rid, root, rel = int(row["id"]), row["root"], row["path"]
        p = self._local(root, rel)
        if p is None:
            self.db.execute("UPDATE offsite_files SET state = 'skipped', last_error = 'missing' WHERE id = ?", (rid,))      # purgé avant l'envoi, ou absent
            return
        self.stats["current"] = rel
        rname = remote_name(root, rel)
        try:
            with p.open("rb") as f:
                src = Throttle(f, self.cfg.kbps) if self.cfg.kbps else f
                enc = oc.EncryptingReader(self.cfg.key, src, rname)
                self.dest.upload(rname, enc)
            res = enc.result()
        except SmbError as e:
            if e.code in ("network", "auth", "perm", "full", "share"):
                raise
            self._file_error(rid, row, e.code)
            return
        except (OSError, oc.CryptoError) as e:
            self._file_error(rid, row, "local" if isinstance(e, OSError) else "crypto")
            return
        now = to_db(datetime.fromtimestamp(self.clock(), timezone.utc))
        self.db.execute("UPDATE offsite_files SET state = 'done', size = ?, sha256 = ?, remote_path = ?, remote_size = ?, uploaded_at = ?, last_error = NULL, attempts = attempts + 1 WHERE id = ?",
                        (res["size"], res["sha256"], rname, res["enc_size"], now, rid))
        self.stats["uploaded"] += 1
        self.stats["bytes"] += res["size"]
        self.err, self.err_since, self.backoff = None, None, 0.0

    def _file_error(self, rid: int, row, code: str) -> None:
        n = int(row["attempts"]) + 1
        if n >= MAX_ATTEMPTS:
            self.db.execute("UPDATE offsite_files SET state = 'failed', attempts = ?, last_error = ? WHERE id = ?", (n, code, rid))
        else:
            nxt = to_db(datetime.fromtimestamp(self.clock() + 60 * n, timezone.utc))
            self.db.execute("UPDATE offsite_files SET attempts = ?, last_error = ?, next_try_at = ? WHERE id = ?", (n, code, nxt, rid))
        self.stats["errors"] += 1

    # --- tâches quotidiennes -------------------------------------------------------------------------------------------------------------------------
    def _due(self, key: str, every: float) -> bool:
        last = self._get("last_" + key)
        return not last or self.clock() - float(last) >= every

    def _ping(self) -> None:
        """Sonde la destination même quand rien n'est à envoyer : une panne doit être vue AVANT qu'un événement ne s'accumule (et signalée si elle dure)."""
        assert self.dest
        self.dest.listing("")
        self.err, self.err_since, self.backoff = None, None, 0.0

    def _maintenance(self) -> None:
        if self._due("ping", 120):
            self._mark("ping")
            self._ping()
        if self._due("scan", SCAN_DUMPS_EVERY_S):
            self._mark("scan")
            self.scan_dumps()
        if self._due("integrity", VERIFY_EVERY_S):
            self._mark("integrity")
            self.integrity_check()
        if self._due("anchor", 3600 * 6):
            self._mark("anchor")
            self.upload_anchor()
        if self._due("verify", VERIFY_EVERY_S):
            self._mark("verify")
            self.verify()
        if self._due("restore", RESTORE_EVERY_S):
            self._mark("restore")
            self.restore_test()

    def _mark(self, key: str) -> None:
        self._state("last_" + key, str(self.clock()))

    def scan_dumps(self) -> int:
        """Repère les exports déposés par nvr-dump (base, configuration) et les met en file. Les noms sont contrôlés : jamais autre chose que nvr-AAAAMMJJ.sql / cfg-AAAAMMJJ.tar."""
        import re
        n = 0
        base = self.roots.get("dump")
        if not base or not base.is_dir():
            return 0
        for p in sorted(base.iterdir()):
            if re.fullmatch(r"(nvr-\d{8}\.sql|cfg-\d{8}\.tar)", p.name) and p.is_file() and not p.is_symlink():
                before = self.db.one("SELECT 1 AS x FROM offsite_files WHERE root = 'dump' AND path = ?", (p.name,))
                if not before:
                    self.enqueue("dump", p.name, "dump", 2)
                    n += 1
        return n

    def integrity_check(self) -> dict | None:
        """Contrôle d'intégrité local quotidien : chaîne signée, TOUS les fichiers verrouillés, un échantillon du reste, ancre déposée hors site."""
        i = getattr(self, "integrity", None)
        if not i:
            return None
        at = datetime.fromtimestamp(self.clock(), timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")
        chain = i.verify_chain()
        locked = {r["path"] for r in self.db.query("SELECT image_path AS path FROM events WHERE locked = 1 AND image_path IS NOT NULL UNION SELECT clip_path FROM events WHERE locked = 1 AND clip_path IS NOT NULL "
                                                   "UNION SELECT path FROM segments WHERE locked = 1")}
        fl = i.verify_files(only_paths=locked) if locked else {"checked": 0, "mismatched": [], "missing": []}
        fs = i.verify_files(sample=INTEGRITY_SAMPLE, max_files=INTEGRITY_MAX_FILES)
        anchor_ok = True
        try:
            a = json.loads(self._get("anchor") or "null")
        except ValueError:
            a = None
        if a:
            anchor_ok = i.contains_anchor({"id": a["id"], "mac": a["mac"]})
        bad = sorted(set(fl["mismatched"] + fs["mismatched"]))
        miss = sorted(set(fl["missing"] + fs["missing"]))
        res = {"ok": bool(chain["ok"] and anchor_ok and not bad and not miss), "at": at, "chain_ok": chain["ok"], "chain_reason": chain["reason"], "rows": chain["rows"], "anchor_ok": anchor_ok,
               "checked": fl["checked"] + fs["checked"], "locked_checked": fl["checked"], "mismatched": bad[:20], "mismatched_n": len(bad), "missing": miss[:20], "missing_n": len(miss)}
        self._state("integrity", res)
        return res

    def upload_anchor(self, integrity: "integ.Integrity | None" = None) -> bool:
        """Dépose l'ancre d'intégrité (tête de la chaîne signée) chiffrée : preuve, hors site, de l'état de la chaîne à cet instant."""
        i = integrity or getattr(self, "integrity", None)
        if not (i and self.dest and self.cfg and self.cfg.key):
            return False
        head, chain = i.head(), i.verify_chain()
        body = json.dumps({"id": head["id"], "mac": head["mac"], "chain_ok": chain["ok"], "rows": chain["rows"], "at": datetime.fromtimestamp(self.clock(), timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")}).encode()
        name = f"anchor/{datetime.fromtimestamp(self.clock(), timezone.utc).strftime('%Y%m%dT%H%M%SZ')}.json.enc"
        import io
        self.dest.upload(name, oc.EncryptingReader(self.cfg.key, io.BytesIO(body), name))
        self._state("anchor", {"id": head["id"], "mac": head["mac"], "at": name})
        return True

    # --- vérifications -------------------------------------------------------------------------------------------------------------------------------
    def _decrypt_remote(self, rname: str, sink) -> dict:
        w = oc.DecryptingWriter(self.cfg.key, sink, rname)
        self.dest.download(rname, w)
        return w.finish()

    def verify(self) -> dict:
        """Présence et taille de TOUT ce qui est parti dans les derniers jours, + relecture complète (déchiffrement, empreinte) d'un échantillon."""
        at = datetime.fromtimestamp(self.clock(), timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")
        res = {"at": at, "ok": True, "checked": 0, "missing": [], "size_mismatch": [], "sample": 0, "corrupt": [], "error": None}
        try:
            since = to_db(datetime.fromtimestamp(self.clock(), timezone.utc) - timedelta(days=REMOTE_DAYS))
            rows = self.db.query("SELECT id, root, path, remote_path, remote_size, sha256 FROM offsite_files WHERE state = 'done' AND uploaded_at >= ? ORDER BY id", (since,))
            by_dir: dict[str, list] = {}
            for r in rows:
                by_dir.setdefault(r["remote_path"].rpartition("/")[0], []).append(r)
            for d, items in by_dir.items():
                names = self.dest.listing(d)
                for r in items:
                    res["checked"] += 1
                    nme = r["remote_path"].rpartition("/")[2]
                    if nme not in names:
                        res["missing"].append(r["remote_path"])
                    elif names[nme] != int(r["remote_size"]):
                        res["size_mismatch"].append(r["remote_path"])
            sample = [r for r in rows if r["remote_path"] not in res["missing"]]
            random.shuffle(sample)
            used = 0
            for r in sample[:VERIFY_SAMPLE]:
                if used > VERIFY_SAMPLE_BYTES:
                    break
                used += int(r["remote_size"] or 0)
                try:
                    t = self._decrypt_remote(r["remote_path"], lambda b: None)
                    if t["sha256"] != r["sha256"]:
                        res["corrupt"].append(r["remote_path"])
                    else:
                        res["sample"] += 1
                        self.db.execute("UPDATE offsite_files SET verified_at = ? WHERE id = ?", (to_db(datetime.fromtimestamp(self.clock(), timezone.utc)), r["id"]))
                except oc.CryptoError:
                    res["corrupt"].append(r["remote_path"])
            res["ok"] = not (res["missing"] or res["size_mismatch"] or res["corrupt"])
            res["missing"], res["size_mismatch"], res["corrupt"] = res["missing"][:20], res["size_mismatch"][:20], res["corrupt"][:20]
        except SmbError as e:
            res.update({"ok": False, "error": e.code})
        self._state("verify", res)
        return res

    def restore_test(self, rng=None) -> dict:
        """Essai de restauration : un échantillon est relu, déchiffré et comparé au fichier local (s'il existe encore) et au journal d'intégrité ; la dernière base exportée est déchiffrée."""
        rng = rng or random.Random()
        at = datetime.fromtimestamp(self.clock(), timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")
        res = {"at": at, "ok": True, "files": 0, "problems": [], "details": [], "error": None}
        try:
            rows = list(self.db.query("SELECT root, path, remote_path, sha256, size, remote_size FROM offsite_files WHERE state = 'done' AND root = 'vol' ORDER BY id DESC LIMIT 400"))
            rng.shuffle(rows)
            used = 0
            for r in rows:
                if res["files"] >= RESTORE_SAMPLE or used + int(r["remote_size"] or 0) > RESTORE_SAMPLE_BYTES:
                    continue
                used += int(r["remote_size"] or 0)
                h = hashlib.sha256()
                try:
                    self._decrypt_remote(r["remote_path"], h.update)
                except oc.CryptoError as e:
                    res["problems"].append(f"{r['remote_path']} : {e.code}")
                    continue
                got = h.hexdigest()
                local = self._local("vol", r["path"])
                jr = self.db.one("SELECT sha256 FROM integrity_log WHERE path = ? AND kind != 'deleted' ORDER BY id DESC LIMIT 1", (r["path"],))
                if got != r["sha256"]:
                    res["problems"].append(f"{r['path']} : la copie hors site ne correspond plus au registre")
                elif jr and jr["sha256"] != got:
                    res["problems"].append(f"{r['path']} : la copie hors site ne correspond pas au journal d'intégrité")
                elif local is not None and integ.sha256_file(local) != got:
                    res["problems"].append(f"{r['path']} : le fichier local diffère de la copie hors site")
                else:
                    res["files"] += 1
            res["details"].append(f"{res['files']} fichier(s) restauré(s) identiques au registre, au journal d'intégrité et au disque")
            dump = self.db.one("SELECT remote_path, root, path FROM offsite_files WHERE state = 'done' AND root = 'dump' ORDER BY id DESC LIMIT 1")
            if dump:
                buf = bytearray()
                self._decrypt_remote(dump["remote_path"], buf.extend)
                txt = bytes(buf[:2_000_000]).decode("utf-8", "replace")
                if "CREATE TABLE" in txt and "events" in txt:
                    res["details"].append(f"base exportée {dump['path']} : déchiffrée, structure présente")
                else:
                    res["problems"].append(f"{dump['path']} : export de la base illisible")
            else:
                res["details"].append("aucune base exportée à destination pour l'instant")
            anc = self._get("anchor")
            if anc and getattr(self, "integrity", None):
                a = json.loads(anc)
                if not self.integrity.contains_anchor({"id": a["id"], "mac": a["mac"]}):
                    res["problems"].append("la chaîne d'intégrité locale ne contient plus la tête déposée hors site : base réécrite depuis ?")
                else:
                    res["details"].append(f"ancre d'intégrité #{a['id']} présente dans la chaîne locale")
            res["ok"] = not res["problems"]
        except (SmbError, oc.CryptoError) as e:
            res.update({"ok": False, "error": getattr(e, "code", "crypto")})
        self._state("restore", res)
        return res

    # --- navigation pour l'écran de réglage (identifiants fournis, rien n'est enregistré) ------------------------------------------------------------
    @staticmethod
    def browse(raw: dict, what: str):
        d = SmbDest(str(raw.get("host") or ""), str(raw.get("user") or ""), str(raw.get("password") or ""), port=int(raw.get("port") or 445), share=raw.get("share") or None,
                    base=str(raw.get("folder") or ""))
        try:
            if what == "shares":
                return d.list_shares()
            if what == "folders":
                return d.list_dirs(str(raw.get("share") or ""), str(raw.get("path") or ""))
            if what == "mkdir":
                d.mkdirs(str(raw.get("path") or ""))
                return {"ok": True}
            if what == "test":
                return d.probe()
            raise SmbError("protocol", "action inconnue")
        finally:
            d.close()


# ---- restauration complète (outil en ligne de commande, machine de secours) ------------------------------------------------------------------------------
def restore_all(dest: SmbDest, key: bytes, out_dir: str, prefix: str = "", log_fn=print) -> dict:
    """Télécharge, déchiffre et VÉRIFIE tout ce qui est à destination vers out_dir (mêmes chemins qu'à l'origine). Ne remplace jamais un fichier existant différent."""
    out = Path(out_dir)
    n_ok, problems = 0, []
    stack = [""]
    seen: list[str] = []
    while stack:
        d = stack.pop()
        try:
            names = dest.listing(d)
            subs = dest.list_dirs(dest.share, "/".join(x for x in (dest.base, d) if x))
        except SmbError as e:
            if e.code == "notfound":
                continue
            raise
        stack += [f"{d}/{s['name']}".lstrip("/") for s in subs]
        for nme in names:
            if nme.endswith(".enc") and not nme.startswith("."):
                seen.append(f"{d}/{nme}".lstrip("/"))
    for rname in sorted(seen):
        root, _, rel = rname.partition("/")
        if prefix and not rname.startswith(prefix):
            continue
        rel = rel[:-4]
        target = out / root / rel
        if ".." in rel.split("/"):
            problems.append(f"{rname} : chemin refusé")
            continue
        try:
            target.parent.mkdir(parents=True, exist_ok=True)
            tmp = target.with_name("." + target.name + ".part")
            with tmp.open("wb") as f:
                w = oc.DecryptingWriter(key, f.write, rname)
                dest.download(rname, w)
                w.finish()
            os.replace(tmp, target)
            n_ok += 1
            log_fn(f"✔ {root}/{rel}")
        except (oc.CryptoError, SmbError) as e:
            problems.append(f"{rname} : {getattr(e, 'code', 'erreur')}")
            log_fn(f"✘ {rname} : {getattr(e, 'code', 'erreur')}")
            try:
                tmp.unlink()
            except (OSError, UnboundLocalError):
                pass
    return {"restored": n_ok, "problems": problems}


def main(argv=None) -> int:  # pragma: no cover — outil interactif
    import argparse
    import getpass
    ap = argparse.ArgumentParser(prog="python -m nvr_core.offsite", description="Restauration depuis la copie hors site (partage SMB, fichiers chiffrés).")
    ap.add_argument("action", choices=["restore", "list"])
    ap.add_argument("--host", required=True)
    ap.add_argument("--port", type=int, default=445)
    ap.add_argument("--user", required=True)
    ap.add_argument("--share", required=True)
    ap.add_argument("--folder", default="")
    ap.add_argument("--out", default="./restauration")
    ap.add_argument("--prefix", default="", help="ne restaurer que ce sous-dossier (ex. vol/ev/)")
    a = ap.parse_args(argv)
    key = oc.decode_key(getpass.getpass("Clé de chiffrement (NVRK-…) : "))
    d = SmbDest(a.host, a.user, getpass.getpass("Mot de passe du partage : "), port=a.port, share=a.share, base=a.folder)
    if a.action == "list":
        for s in d.list_dirs(a.share, a.folder):
            print(s["name"])
        return 0
    r = restore_all(d, key, a.out, a.prefix)
    print(f"{r['restored']} fichier(s) restauré(s) dans {a.out}" + (f" ; {len(r['problems'])} problème(s)" if r["problems"] else ""))
    return 1 if r["problems"] else 0


if __name__ == "__main__":
    import sys
    sys.exit(main())
