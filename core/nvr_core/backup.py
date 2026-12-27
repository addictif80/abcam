"""Sauvegarde HORS SITE chiffrée (restic) des éléments irremplaçables, avec contrôle d'intégrité et essai de restauration.

CE QUI EST SAUVEGARDÉ (et pourquoi pas tout) : les événements et segments VERROUILLÉS (images, vignettes, clips, vidéos), la base de données (comptes, droits, réglages chiffrés,
métadonnées), la configuration et les CLÉS (sans elles les secrets chiffrés de la base sont illisibles), et l'ancre d'intégrité. Pas les 7 jours d'enregistrement continu qui
tournent (plusieurs To) : ils se renouvellent et leur perte est acceptée ; ce qu'on a verrouillé ne l'est pas.

CONFIDENTIALITÉ : restic chiffre côté client (AES-256 + Poly1305) avec un mot de passe qui NE QUITTE JAMAIS cette machine (/etc/nvr/backup.env, root:nvr-backup 0640).
Le serveur distant ne voit que des blocs chiffrés. SANS CE MOT DE PASSE LA SAUVEGARDE EST ILLISIBLE : il est affiché une fois à l'installation (à ranger dans votre gestionnaire).

FIABILITÉ : (1) `restic check` hebdomadaire (relecture d'une partie des données, tout le dépôt couvert en une semaine) ; (2) ESSAI DE RESTAURATION mensuel : un échantillon est
restauré puis comparé au journal d'intégrité local, et l'ancre signée est comparée à la base ; (3) alerte si aucune sauvegarde réussie depuis 36 h.

ANTI-ALTÉRATION : chaque sauvegarde embarque l'ANCRE d'intégrité (tête de la chaîne signée, voir integrity.py). Si quelqu'un réécrit la base locale (même avec la clé), la chaîne
locale ne contient plus la tête de l'ancre hors site → détecté. Si le dépôt distant accepte l'effacement par ce serveur, un attaquant ayant pris la machine peut aussi effacer les
sauvegardes : utilisez un dépôt en AJOUT SEUL (rest-server --append-only, ou verrouillage d'objets S3) pour que la protection tienne même dans ce cas (voir docs/SAUVEGARDE.md).
"""
import fcntl
import hashlib
import hmac
import json
import logging
import os
import random
import re
import shlex
import shutil
import subprocess
import sys
import tempfile
import time
from datetime import datetime, timezone
from pathlib import Path

from . import integrity as integ
from .db import Db

log = logging.getLogger("nvr.backup")
KEEP = {"daily": 14, "weekly": 8, "monthly": 12}
STALE_H = 36
SAMPLE_FILES = 20
SAMPLE_MAX_BYTES = 400 * 1024 * 1024


class BackupError(Exception):
    """code court : config | repo | auth | dump | restic | busy | timeout | integrity | unknown"""

    def __init__(self, code: str, detail: str = ""):
        super().__init__(code)
        self.code, self.detail = code, detail


def parse_env(text: str) -> dict:
    out = {}
    for line in text.splitlines():
        line = line.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        k, v = line.split("=", 1)
        v = v.strip()
        if len(v) >= 2 and v[0] == v[-1] and v[0] in "'\"":
            v = v[1:-1]
        out[k.strip()] = v
    return out


def repo_kind(repo: str) -> str:
    return "sftp" if repo.startswith("sftp:") else "s3" if repo.startswith("s3:") else "rest" if repo.startswith("rest:") else "local"


def mask_repo(repo: str) -> str:
    """Affichage sans identifiants (un dépôt REST peut contenir user:motdepasse@)."""
    return re.sub(r"(//[^/@:]+):[^@/]+@", r"\1:***@", repo)


class Config:
    def __init__(self, env: dict, state_dir: str, work_dir: str, root: str, etc: str = "/etc/nvr"):
        self.env, self.state, self.work, self.root, self.etc = env, Path(state_dir), Path(work_dir), Path(root), Path(etc)
        self.repo = env.get("RESTIC_REPOSITORY", "")
        if not self.repo or not (env.get("RESTIC_PASSWORD") or env.get("RESTIC_PASSWORD_FILE")):
            raise BackupError("config", "dépôt ou mot de passe manquant (lancez `nvr-backup setup`)")

    @classmethod
    def load(cls, path: str = "/etc/nvr/backup.env", **kw) -> "Config":
        try:
            env = parse_env(Path(path).read_text())
        except OSError as e:
            raise BackupError("config", f"{path} illisible : {e.strerror}") from e
        return cls(env, **kw)

    def secrets(self) -> list[str]:
        keys = ("RESTIC_PASSWORD", "AWS_SECRET_ACCESS_KEY", "AWS_ACCESS_KEY_ID", "AWS_SESSION_TOKEN", "B2_ACCOUNT_KEY")
        return [v for k, v in self.env.items() if k in keys and v and len(v) >= 6]


def scrub(text: str, cfg: Config | None, n: int = 300) -> str:
    """Texte d'erreur pour l'affichage : jamais un secret, borné."""
    t = text or ""
    if cfg:
        for s in cfg.secrets():
            t = t.replace(s, "***")
        t = t.replace(cfg.repo, mask_repo(cfg.repo))
    return re.sub(r"\s+", " ", t).strip()[:n]


class Runner:
    def __init__(self, cfg: Config, db: Db, key: bytes | None, dump=None, restic: str | None = None, now=None):
        self.cfg, self.db, self.key = cfg, db, key
        self.restic_bin = restic or shutil.which("restic") or "restic"
        self.dump = dump or self._mariadb_dump
        self.now = now or (lambda: datetime.now(timezone.utc))
        self.status_path = cfg.state / "status.json"
        self.integ = integ.Integrity(db, str(cfg.root), key) if key else None

    # --- état ---------------------------------------------------------------------------------------------------------------------------------------
    def status(self) -> dict:
        try:
            return json.loads(self.status_path.read_text())
        except (OSError, ValueError):
            return {}

    def _save(self, **parts) -> dict:
        st = self.status()
        for k, v in parts.items():
            st[k] = v
        st["updated_at"] = self.now().strftime("%Y-%m-%dT%H:%M:%SZ")
        st["configured"] = True
        st["repo"] = {"kind": repo_kind(self.cfg.repo), "display": mask_repo(self.cfg.repo)}
        self.cfg.state.mkdir(parents=True, exist_ok=True)
        tmp = self.status_path.with_suffix(".tmp")
        tmp.write_text(json.dumps(st, ensure_ascii=False, indent=1))
        os.replace(tmp, self.status_path)
        return st

    # --- restic -------------------------------------------------------------------------------------------------------------------------------------
    def _env(self) -> dict:
        e = {**os.environ, **self.cfg.env, "RESTIC_CACHE_DIR": str(self.cfg.work / "cache")}
        e.pop("RESTIC_PROGRESS_FPS", None)
        return e

    def _args(self) -> list[str]:
        a = [self.restic_bin]
        sftp = self.cfg.env.get("RESTIC_SFTP_COMMAND")
        if sftp:
            a += ["-o", f"sftp.command={sftp}"]
        return a

    def _run(self, args: list[str], timeout: int = 6 * 3600, check: bool = True) -> subprocess.CompletedProcess:
        self.cfg.work.mkdir(parents=True, exist_ok=True)
        try:
            p = subprocess.run(self._args() + args, capture_output=True, text=True, timeout=timeout, env=self._env())
        except subprocess.TimeoutExpired as e:
            raise BackupError("timeout", "délai dépassé") from e
        except OSError as e:
            raise BackupError("restic", f"restic inutilisable : {e.strerror}") from e
        if check and p.returncode != 0:
            err = (p.stderr or p.stdout or "")
            low = err.lower()
            code = "auth" if any(w in low for w in ("wrong password", "permission denied", "unauthorized", "access denied", "invalid access key", "signature")) else \
                "repo" if any(w in low for w in ("unable to open", "is there a repository", "connection", "no such host", "dial", "timeout", "does not exist", "no route")) else "restic"
            raise BackupError(code, scrub(err, self.cfg))
        return p

    def init_repo(self) -> None:
        self._run(["init"], timeout=300)

    def reachable(self) -> None:
        self._run(["cat", "config"], timeout=120)

    # --- contenu ------------------------------------------------------------------------------------------------------------------------------------
    def locked_files(self) -> tuple[list[str], int]:
        """Chemins relatifs des fichiers des événements et segments VERROUILLÉS qui existent encore ; nombre de manquants."""
        rels: list[str] = []
        for r in self.db.query("SELECT image_path, thumb_path, clip_path, bbox_image_path FROM events WHERE locked = 1"):
            rels += [r[k] for k in ("image_path", "thumb_path", "clip_path", "bbox_image_path") if r[k]]
        rels += [r["path"] for r in self.db.query("SELECT path FROM segments WHERE locked = 1")]
        seen, ok, missing = set(), [], 0
        for rel in rels:
            if rel in seen or ".." in rel.split("/") or rel.startswith("/"):
                continue
            seen.add(rel)
            if (self.cfg.root / rel).is_file():
                ok.append(rel)
            else:
                missing += 1
        return ok, missing

    def config_files(self) -> list[str]:
        out = []
        etc = self.cfg.etc
        if etc.is_dir():
            for p in sorted(etc.rglob("*")):
                if p.is_file() and p.name not in ("backup.env", "backup_ed25519", "backup_known_hosts") and "tls" not in p.parts:
                    out.append(str(p))
        return out

    def _mariadb_dump(self, dest: Path) -> None:
        exe = shutil.which("mariadb-dump") or shutil.which("mysqldump")
        if not exe:
            raise BackupError("dump", "mariadb-dump absent")
        with dest.open("wb") as f:
            p = subprocess.run([exe, "--single-transaction", "--no-tablespaces", "--default-character-set=utf8mb4", "nvr"], stdout=f, stderr=subprocess.PIPE, timeout=1800)
        if p.returncode != 0:
            raise BackupError("dump", scrub(p.stderr.decode("utf-8", "replace"), self.cfg))

    def anchor(self) -> dict:
        """Ancre d'intégrité : tête de chaîne + vérification de la chaîne, signée (HMAC) avec la clé du journal."""
        if not self.integ:
            return {"enabled": False}
        head = self.integ.head()
        chain = self.integ.verify_chain()
        a = {"enabled": True, "at": self.now().strftime("%Y-%m-%dT%H:%M:%SZ"), "id": head["id"], "mac": head["mac"], "chain_ok": chain["ok"], "rows": chain["rows"]}
        a["sig"] = hmac.new(self.key, json.dumps({k: a[k] for k in sorted(a)}, sort_keys=True).encode(), hashlib.sha256).hexdigest()
        return a

    @staticmethod
    def anchor_valid(a: dict, key: bytes) -> bool:
        if not a.get("enabled"):
            return True
        body = {k: v for k, v in a.items() if k != "sig"}
        want = hmac.new(key, json.dumps({k: body[k] for k in sorted(body)}, sort_keys=True).encode(), hashlib.sha256).hexdigest()
        return hmac.compare_digest(want, str(a.get("sig", "")))

    # --- sauvegarde ---------------------------------------------------------------------------------------------------------------------------------
    def backup(self) -> dict:
        self.cfg.work.mkdir(parents=True, exist_ok=True)
        lock = open(self.cfg.work / "run.lock", "w")
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except OSError:
            raise BackupError("busy", "une autre opération est en cours") from None
        t0 = time.monotonic()
        started = self.now().strftime("%Y-%m-%dT%H:%M:%SZ")
        stage = self.cfg.work / "stage"
        shutil.rmtree(stage, ignore_errors=True)
        stage.mkdir(parents=True, mode=0o700)
        try:
            self.reachable()
            self.dump(stage / "nvr.sql")
            if not (stage / "nvr.sql").is_file() or (stage / "nvr.sql").stat().st_size < 200:
                raise BackupError("dump", "export de la base vide")
            anchor = self.anchor()
            (stage / "integrity-anchor.json").write_text(json.dumps(anchor, indent=1))
            files, missing = self.locked_files()
            listing = stage / "files.txt"
            paths = [str(stage / "nvr.sql"), str(stage / "integrity-anchor.json")] + self.config_files() + [str(self.cfg.root / r) for r in files]
            listing.write_text("\n".join(paths) + "\n")
            args = ["backup", "--json", "--tag", "nvr", "--host", "nvr", "--files-from", str(listing), "--read-concurrency", "2"]
            lim = self.cfg.env.get("NVR_BACKUP_LIMIT_UPLOAD_KBPS")
            if lim and lim.isdigit() and int(lim) > 0:
                args += ["--limit-upload", lim]
            p = self._run(args)
            summary = {}
            for line in p.stdout.splitlines():
                try:
                    j = json.loads(line)
                except ValueError:
                    continue
                if j.get("message_type") == "summary":
                    summary = j
            res = {"ok": True, "at": started, "snapshot": str(summary.get("snapshot_id", ""))[:12], "files": int(summary.get("total_files_processed", 0)), "bytes": int(summary.get("total_bytes_processed", 0)),
                   "added_bytes": int(summary.get("data_added", 0)), "locked_files": len(files), "locked_missing": missing, "duration_s": int(time.monotonic() - t0), "anchor_id": anchor.get("id"), "error": None}
            forget = self._forget()
            res["forget"] = forget
            self._save(backup={**res, "last_ok_at": started}, anchor=anchor)
            return res
        except BackupError as e:
            self._save(backup={**(self.status().get("backup") or {}), "ok": False, "at": started, "error": e.code, "detail": e.detail, "duration_s": int(time.monotonic() - t0)})
            raise
        finally:
            shutil.rmtree(stage, ignore_errors=True)               # la base exportée contient des empreintes de mots de passe : jamais laissée sur le disque
            lock.close()

    def _forget(self) -> str:
        """Rotation des instantanés. Refusée par un dépôt en ajout seul : c'est NORMAL (non bloquant). Le nettoyage physique (prune) a lieu le dimanche."""
        args = ["forget", "--tag", "nvr", "--host", "nvr"] + [x for k, v in KEEP.items() for x in (f"--keep-{k}", str(v))]
        if self.now().weekday() == 6:
            args.append("--prune")
        p = self._run(args, timeout=3 * 3600, check=False)
        return "ok" if p.returncode == 0 else "refusé (dépôt en ajout seul ?)"

    # --- vérification du dépôt ----------------------------------------------------------------------------------------------------------------------
    def check(self) -> dict:
        n = self.now().weekday() + 1
        at = self.now().strftime("%Y-%m-%dT%H:%M:%SZ")
        try:
            self._run(["check", f"--read-data-subset={n}/7"], timeout=6 * 3600)
            res = {"ok": True, "at": at, "subset": f"{n}/7", "error": None}
        except BackupError as e:
            self._save(check={"ok": False, "at": at, "subset": f"{n}/7", "error": e.code, "detail": e.detail})
            raise
        self._save(check=res)
        return res

    # --- essai de restauration ----------------------------------------------------------------------------------------------------------------------
    def restore_test(self, rng=None) -> dict:
        rng = rng or random.Random()
        at = self.now().strftime("%Y-%m-%dT%H:%M:%SZ")
        tmp = Path(tempfile.mkdtemp(prefix="restore-", dir=str(self.cfg.work)))
        details: list[str] = []
        try:
            snaps = json.loads(self._run(["snapshots", "--json", "--tag", "nvr", "--latest", "1"]).stdout or "[]")
            if not snaps:
                raise BackupError("restic", "aucun instantané")
            snap = snaps[-1]["short_id"] if "short_id" in snaps[-1] else snaps[-1]["id"][:8]
            listing = [json.loads(x) for x in self._run(["ls", snap, "--json"]).stdout.splitlines() if x.strip().startswith("{")]
            nodes = [n for n in listing if n.get("type") == "file"]
            by_name = {Path(n["path"]).name: n["path"] for n in nodes}
            need = [p for nme, p in by_name.items() if nme in ("nvr.sql", "integrity-anchor.json")]
            if len(need) != 2:
                raise BackupError("integrity", "instantané sans base ni ancre")
            media = [n for n in nodes if str(n["path"]).startswith(str(self.cfg.root) + "/")]
            rng.shuffle(media)
            picked, total = [], 0
            for n in media:
                if len(picked) >= SAMPLE_FILES or total + int(n.get("size", 0)) > SAMPLE_MAX_BYTES:
                    continue
                picked.append(n)
                total += int(n.get("size", 0))
            inc = []
            for pth in need + [n["path"] for n in picked]:
                inc += ["--include", pth]
            self._run(["restore", snap, "--target", str(tmp)] + inc, timeout=3 * 3600)
            problems: list[str] = []
            sql = next(tmp.rglob("nvr.sql"), None)
            text = sql.read_text(errors="replace") if sql else ""
            if not (sql and "CREATE TABLE `events`" in text and "CREATE TABLE `integrity_log`" in text and "Dump completed" in text):
                problems.append("export de la base incomplet ou illisible")
            else:
                details.append(f"base : {sql.stat().st_size // 1024} Ko, structure complète")
            anchor = json.loads(next(tmp.rglob("integrity-anchor.json")).read_text())
            if self.key:
                if not self.anchor_valid(anchor, self.key):
                    problems.append("ancre d'intégrité : signature invalide")
                elif self.integ and not self.integ.contains_anchor(anchor):
                    problems.append("la chaîne d'intégrité locale ne contient plus la tête enregistrée hors site : base réécrite depuis la sauvegarde ?")
                else:
                    details.append(f"ancre d'intégrité #{anchor.get('id')} : signature valide, présente dans la chaîne locale")
            ok_files = 0
            for n in picked:
                rel = str(Path(n["path"]).relative_to(self.cfg.root))
                got = next(iter(tmp.rglob(Path(n["path"]).name)), None)
                local = self.cfg.root / rel
                rec = self.db.one("SELECT sha256 FROM integrity_log WHERE path = ? AND kind != 'deleted' ORDER BY id DESC LIMIT 1", (rel,)) if self.integ else None
                if not got:
                    problems.append(f"{rel} : non restauré")
                    continue
                h = integ.sha256_file(got)
                if rec and h != rec["sha256"]:
                    problems.append(f"{rel} : la copie sauvegardée ne correspond pas au journal d'intégrité")
                elif local.is_file() and integ.sha256_file(local) != h:
                    problems.append(f"{rel} : le fichier local diffère de la sauvegarde")
                else:
                    ok_files += 1
            details.append(f"{ok_files}/{len(picked)} fichiers restaurés identiques au journal et au disque")
            res = {"ok": not problems, "at": at, "snapshot": snap, "files": len(picked), "problems": problems, "details": details, "error": None if not problems else "integrity"}
            self._save(restore_test=res)
            if problems:
                raise BackupError("integrity", " ; ".join(problems)[:300])
            return res
        except BackupError as e:
            if e.code != "integrity":
                self._save(restore_test={"ok": False, "at": at, "error": e.code, "detail": e.detail, "problems": [], "details": details})
            raise
        finally:
            shutil.rmtree(tmp, ignore_errors=True)

    # --- intégrité locale ---------------------------------------------------------------------------------------------------------------------------
    def verify(self, sample: float = 0.02, max_files: int = 400) -> dict:
        if not self.integ:
            raise BackupError("config", "clé d'intégrité absente (/etc/nvr/integrity.key)")
        at = self.now().strftime("%Y-%m-%dT%H:%M:%SZ")
        chain = self.integ.verify_chain()
        locked, _ = self.locked_files()
        files_locked = self.integ.verify_files(only_paths=set(locked))                                   # TOUT ce qui est verrouillé, à chaque passage
        files_sample = self.integ.verify_files(sample=sample, max_files=max_files)                         # + un échantillon du reste
        a = self.status().get("anchor") or {}
        anchor_ok = self.integ.contains_anchor(a) if a.get("enabled") else True
        bad = sorted(set(files_locked["mismatched"] + files_sample["mismatched"]))
        miss = sorted(set(files_locked["missing"] + files_sample["missing"]))
        res = {"ok": bool(chain["ok"] and anchor_ok and not bad and not miss), "at": at, "chain_ok": chain["ok"], "chain_reason": chain["reason"], "rows": chain["rows"], "anchor_ok": anchor_ok,
               "checked": files_locked["checked"] + files_sample["checked"], "locked_checked": files_locked["checked"], "mismatched": bad[:20], "mismatched_n": len(bad), "missing": miss[:20], "missing_n": len(miss)}
        self._save(integrity=res)
        return res


def alerts(status: dict, now: datetime | None = None) -> list[str]:
    """Problèmes à signaler aux administrateurs (utilisé par le panneau)."""
    now = now or datetime.now(timezone.utc)
    out: list[str] = []
    if not status.get("configured"):
        return out
    b = status.get("backup") or {}
    last = b.get("last_ok_at")
    age_h = (now - datetime.strptime(last, "%Y-%m-%dT%H:%M:%SZ").replace(tzinfo=timezone.utc)).total_seconds() / 3600 if last else None
    if age_h is None or age_h > STALE_H:
        out.append("aucune sauvegarde réussie depuis " + (f"{int(age_h)} h" if age_h is not None else "toujours"))
    if b.get("ok") is False:
        out.append(f"dernière sauvegarde en échec ({b.get('error')})")
    for k, label in (("check", "contrôle du dépôt"), ("restore_test", "essai de restauration")):
        if (status.get(k) or {}).get("ok") is False:
            out.append(f"{label} en échec ({(status.get(k) or {}).get('error')})")
    i = status.get("integrity") or {}
    if i.get("ok") is False:
        out.append("INTÉGRITÉ : " + ("chaîne rompue" if not i.get("chain_ok") else "ancre hors site absente de la chaîne" if not i.get("anchor_ok") else f"{i.get('mismatched_n', 0)} fichier(s) modifié(s), {i.get('missing_n', 0)} disparu(s)"))
    return out


# =============================================================== ligne de commande ==========================================================================
DEFAULTS = {"env": "/etc/nvr/backup.env", "state": "/var/lib/nvr/backup", "work": "/var/lib/nvr/backup-work", "req": "/var/lib/nvr/backup-req", "etc": "/etc/nvr", "ikey": "/etc/nvr/secrets/integrity.key"}
ACTIONS = ("run", "check", "restore-test", "verify")
USAGE = """Usage : python -m nvr_core.backup <commande>
  setup          (root, interactif) choisit le dépôt hors site, génère le mot de passe, initialise
  run            sauvegarde maintenant (+ contrôle d'intégrité local)
  check          contrôle d'intégrité du dépôt (une partie des données, tout le dépôt en une semaine)
  restore-test   essai de restauration d'un échantillon, comparé au journal d'intégrité et au disque
  verify         vérifie la chaîne d'intégrité et les fichiers locaux
  baseline       inscrit les fichiers existants au journal d'intégrité (référence initiale)
  status         affiche l'état
  requests       traite les demandes déposées par le panneau (service systemd)"""


def _runner() -> Runner:
    d = {k: os.environ.get("NVR_BACKUP_" + k.upper(), v) for k, v in DEFAULTS.items()}
    cfg = Config.load(d["env"], state_dir=d["state"], work_dir=d["work"], root=os.environ.get("NVR_STORAGE_ROOT", "/mnt/nvr"), etc=d["etc"])
    key = integ.load_key(d["ikey"])
    dsn = os.environ.get("NVR_DB", "")
    if not dsn:
        raise BackupError("config", "NVR_DB absent")
    return Runner(cfg, Db(dsn), key)


def _fmt(e: BackupError) -> str:
    return f"{e.code} : {e.detail}" if e.detail else e.code


def _do(action: str) -> int:
    try:
        r = _runner()
        if action == "run":
            res = r.backup()
            print(f"✔ sauvegarde {res['snapshot']} : {res['locked_files']} fichiers verrouillés, {res['bytes'] // 1024 // 1024} Mo traités, {res['added_bytes'] // 1024 // 1024} Mo ajoutés, {res['duration_s']} s")
            if res["locked_missing"]:
                print(f"! {res['locked_missing']} fichier(s) verrouillé(s) introuvable(s) sur le disque")
            v = r.verify()
            print(("✔" if v["ok"] else "✘") + f" intégrité locale : {v['checked']} fichiers relus, chaîne {'intacte' if v['chain_ok'] else 'ROMPUE'}, {v['mismatched_n']} modifié(s), {v['missing_n']} disparu(s)")
            return 0 if v["ok"] else 1
        if action == "check":
            print("✔ dépôt contrôlé :", r.check()["subset"])
        elif action == "restore-test":
            res = r.restore_test()
            print("✔ restauration essayée :", " ; ".join(res["details"]))
        elif action == "verify":
            v = r.verify(sample=0.10)
            print(("✔" if v["ok"] else "✘") + f" intégrité locale : chaîne {'intacte' if v['chain_ok'] else 'ROMPUE'} ({v['rows']} lignes), {v['checked']} fichiers relus, {v['mismatched_n']} modifié(s), {v['missing_n']} disparu(s), ancre {'ok' if v['anchor_ok'] else 'ABSENTE'}")
            return 0 if v["ok"] else 1
        elif action == "baseline":
            if not r.integ:
                raise BackupError("config", "clé d'intégrité absente")
            print(f"✔ {r.integ.baseline()} fichier(s) inscrits au journal (référence initiale)")
        return 0
    except BackupError as e:
        print("✘", _fmt(e), file=sys.stderr)
        return 1


def _requests() -> int:
    req = Path(os.environ.get("NVR_BACKUP_REQ", DEFAULTS["req"]))
    rc = 0
    for name in ACTIONS:
        f = req / name
        if f.exists():
            try:
                f.unlink()
            except OSError:
                continue
            rc |= _do(name)
    return rc


def _setup() -> int:  # pragma: no cover — interactif, exécuté en root sur la machine
    import getpass
    import grp
    import pwd
    import secrets
    if os.geteuid() != 0:
        print("À lancer en root (sudo).", file=sys.stderr)
        return 2
    etc = Path(DEFAULTS["etc"])
    print("Sauvegarde hors site chiffrée (restic). Où stocker ?\n  1) Serveur SSH / NAS (SFTP, par exemple via Tailscale)\n  2) Stockage compatible S3 (Backblaze B2, Wasabi, Scaleway…)\n  3) Serveur restic REST (rest-server, recommandé : mode « ajout seul »)\n  4) Dossier local ou disque monté (essai uniquement : ce n'est PAS hors site)")
    ch = input("Choix [1-4] : ").strip()
    env: dict[str, str] = {}
    key_files: list[tuple[Path, int]] = []
    if ch == "1":
        host, user = input("Hôte (nom ou adresse Tailscale) : ").strip(), input("Utilisateur SSH : ").strip()
        port, path = input("Port [22] : ").strip() or "22", input("Dossier distant du dépôt (ex. /volume1/sauvegardes/nvr) : ").strip()
        kf = etc / "backup_ed25519"
        if not kf.exists():
            subprocess.run(["ssh-keygen", "-q", "-t", "ed25519", "-N", "", "-C", "nvr-backup", "-f", str(kf)], check=True)
        print("\nClé publique à AUTORISER sur le serveur (fichier ~/.ssh/authorized_keys de cet utilisateur) :\n\n  " + (etc / "backup_ed25519.pub").read_text().strip() + "\n")
        input("Appuyez sur Entrée quand c'est fait… ")
        scan = subprocess.run(["ssh-keyscan", "-p", port, "-t", "ed25519,rsa", host], capture_output=True, text=True, timeout=30).stdout
        if not scan.strip():
            print("Impossible de lire la clé du serveur (hôte/port ?).", file=sys.stderr)
            return 1
        tmpk = etc / "backup_known_hosts"
        tmpk.write_text(scan)
        print("Empreintes du serveur :\n" + subprocess.run(["ssh-keygen", "-lf", str(tmpk)], capture_output=True, text=True).stdout)
        if input("Ce sont bien celles de VOTRE serveur ? (oui/non) : ").strip().lower() != "oui":
            tmpk.unlink()
            return 1
        env["RESTIC_REPOSITORY"] = f"sftp:{user}@{host}:{path}"
        env["RESTIC_SFTP_COMMAND"] = f"ssh -i {kf} -o IdentitiesOnly=yes -o BatchMode=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile={tmpk} -p {port} {user}@{host} -s sftp"
        key_files = [(kf, 0o600), (tmpk, 0o644)]
    elif ch == "2":
        ep, bucket = input("Point d'accès S3 (ex. s3.eu-central-003.backblazeb2.com, ou http://100.x.y.z:9000 pour un MinIO sur Tailscale) : ").strip(), input("Bucket : ").strip()
        env["RESTIC_REPOSITORY"] = f"s3:{ep if ep.startswith(('http://', 'https://')) else 'https://' + ep}/{bucket}/nvr"
        region = input("Région (vide = défaut ; MinIO : laisser vide) : ").strip()
        if region:
            env["AWS_DEFAULT_REGION"] = region
        env["AWS_ACCESS_KEY_ID"], env["AWS_SECRET_ACCESS_KEY"] = input("Identifiant de clé d'accès : ").strip(), getpass.getpass("Clé secrète (saisie masquée) : ").strip()
    elif ch == "3":
        env["RESTIC_REPOSITORY"] = "rest:" + getpass.getpass("URL du serveur REST (ex. https://utilisateur:motdepasse@hote:8000/nvr — saisie masquée) : ").strip()
    elif ch == "4":
        env["RESTIC_REPOSITORY"] = input("Dossier : ").strip()
    else:
        return 2
    kbps = input("Limiter l'envoi en ko/s (vide = sans limite) : ").strip()
    if kbps.isdigit():
        env["NVR_BACKUP_LIMIT_UPLOAD_KBPS"] = kbps
    pw = secrets.token_urlsafe(32)
    env["RESTIC_PASSWORD"] = pw
    print("\n" + "=" * 78 + "\nMOT DE PASSE DE LA SAUVEGARDE (affiché UNE SEULE FOIS) — notez-le dans votre gestionnaire de mots de passe :\n\n    " + pw + "\n\nSans lui, la sauvegarde est DÉFINITIVEMENT illisible (même pour moi). Il est aussi dans /etc/nvr/backup.env sur cette machine, qui est\njustement ce qu'on perd en cas de sinistre : la copie hors machine est indispensable.\n" + "=" * 78)
    if input("Je l'ai noté (oui/non) : ").strip().lower() != "oui":
        print("Abandon : rien n'a été enregistré.")
        return 1
    gid = grp.getgrnam("nvr-backup").gr_gid
    envf = Path(DEFAULTS["env"])
    envf.write_text("".join(f"{k}={shlex.quote(v)}\n" for k, v in env.items()))
    os.chown(envf, 0, gid)
    os.chmod(envf, 0o640)
    uid = pwd.getpwnam("nvr-backup").pw_uid
    for f, mode in key_files:
        os.chown(f, uid, gid)
        os.chmod(f, mode)
    print("Initialisation du dépôt…")
    p = subprocess.run(["runuser", "-u", "nvr-backup", "--", sys.executable, "-m", "nvr_core.backup", "init"], env={**os.environ, "NVR_DB": "x"})
    if p.returncode != 0:
        print("✘ Initialisation impossible : vérifiez l'adresse, les droits et la clé autorisée (rien d'autre n'est modifié ; relancez `setup`).", file=sys.stderr)
        return 1
    print("✔ Dépôt prêt. Première sauvegarde : systemctl start nvr-backup@run.service (suivi : journalctl -u nvr-backup@run -f)")
    return 0


def _init() -> int:
    try:
        d = {k: os.environ.get("NVR_BACKUP_" + k.upper(), v) for k, v in DEFAULTS.items()}
        cfg = Config.load(d["env"], state_dir=d["state"], work_dir=d["work"], root=os.environ.get("NVR_STORAGE_ROOT", "/mnt/nvr"), etc=d["etc"])
        r = Runner(cfg, None, None)                                           # type: ignore[arg-type]
        try:
            r.reachable()
            print("dépôt déjà initialisé")
        except BackupError:
            r.init_repo()
            print("dépôt initialisé")
        r._save(backup={"ok": None, "error": None})
        return 0
    except BackupError as e:
        print("✘", _fmt(e), file=sys.stderr)
        return 1


def main(argv: list[str] | None = None) -> int:
    a = (argv if argv is not None else sys.argv[1:])
    if not a:
        print(USAGE)
        return 2
    c = a[0]
    if c == "setup":
        return _setup()
    if c == "init":
        return _init()
    if c == "requests":
        return _requests()
    if c in ACTIONS or c == "baseline":
        return _do(c)
    if c == "status":
        try:
            st = _runner().status()
        except BackupError as e:
            print("✘", _fmt(e), file=sys.stderr)
            return 1
        print(json.dumps(st, ensure_ascii=False, indent=1))
        for al in alerts(st):
            print("!", al)
        return 0
    print(USAGE)
    return 2


if __name__ == "__main__":
    sys.exit(main())
