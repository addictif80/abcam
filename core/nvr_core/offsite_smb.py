"""Destination SMB (partages réseau : ZimaOS, Synology, Windows, Samba…) : lister les partages et les dossiers, créer, envoyer et relire des fichiers en flux.

Bibliothèque : `pysmb` (licence zlib, Python pur). SMB2 (pas de signature ni de chiffrement SMB3) : le trafic est protégé par Tailscale (WireGuard) ET les fichiers sont chiffrés avant
l'envoi (offsite_crypto) ; ce que voit le serveur distant, ce sont des blocs chiffrés. Aucune requête n'est jamais exécutée sans délai (connexion 15 s, lecture 60 s).

Chaque erreur devient un code court : network | auth | share | perm | notfound | exists | full | protocol. Jamais le texte de la bibliothèque (il peut contenir le nom d'hôte).
"""
import logging
import re
import socket
import threading
import uuid
from datetime import datetime, timezone

log = logging.getLogger("nvr.offsite.smb")
CONNECT_TIMEOUT = 15
IO_TIMEOUT = 60
SPECIAL = re.compile(r"\$$")
BAD_COMPONENT = re.compile(r'[\\/:*?"<>|\x00-\x1f]')


class SmbError(Exception):
    def __init__(self, code: str, detail: str = ""):
        super().__init__(code)
        self.code, self.detail = code, detail


def clean_path(p: str, allow_empty: bool = True) -> str:
    """Chemin relatif propre, avec « / » : refuse « .. », les chemins absolus, les caractères interdits par Windows."""
    parts = [c for c in (p or "").replace("\\", "/").split("/") if c not in ("", ".")]
    for c in parts:
        if c == ".." or BAD_COMPONENT.search(c) or len(c) > 200 or c.endswith((" ", ".")):
            raise SmbError("protocol", f"nom de dossier invalide : {c[:40]!r}")
    if not parts and not allow_empty:
        raise SmbError("protocol", "chemin vide")
    return "/".join(parts)


def _map(e: BaseException) -> SmbError:
    from smb import base as smbbase
    from smb.smb_structs import OperationFailure
    if isinstance(e, SmbError):
        return e
    if isinstance(e, OperationFailure):
        msg = " ".join(str(a) for a in e.args).upper()
        sts = " ".join(f"0X{int(getattr(m, 'status', 0) or 0) & 0xFFFFFFFF:08X}" for m in (getattr(e, "smb_messages", None) or []))
        hay = msg + " " + sts
        if "0XC0000035" in hay or "COLLISION" in hay:
            return SmbError("exists")
        if "LOGON_FAILURE" in hay or "0XC000006D" in hay or "ACCOUNT_" in hay:
            return SmbError("auth")
        if "BAD_NETWORK_NAME" in hay or "0XC00000CC" in hay:
            return SmbError("share")
        if "ACCESS_DENIED" in hay or "0XC0000022" in hay or "SHARING_VIOLATION" in hay or "0XC0000043" in hay:
            return SmbError("perm")
        if "NOT_FOUND" in hay or "NO_SUCH" in hay or "0XC0000034" in hay or "0XC000003A" in hay:
            return SmbError("notfound")
        if "DISK_FULL" in hay or "QUOTA" in hay or "0XC000007F" in hay:
            return SmbError("full")
        return SmbError("protocol", msg[:120])
    if isinstance(e, (smbbase.NotConnectedError, smbbase.SMBTimeout, smbbase.NotReadyError, socket.timeout, TimeoutError, ConnectionError, OSError)):
        return SmbError("network")
    return SmbError("protocol", type(e).__name__)


class _Guard:
    def __init__(self, w):
        self.w, self.err = w, None

    def write(self, b):
        try:
            return self.w.write(b)
        except BaseException as e:  # noqa: BLE001
            self.err = e
            raise


class SmbDest:
    def __init__(self, host: str, user: str, password: str, port: int = 445, share: str | None = None, base: str = "", domain: str = "WORKGROUP", local_name: str = "nvr"):
        if not re.fullmatch(r"[A-Za-z0-9._:\-\[\]]{1,253}", host or ""):
            raise SmbError("protocol", "adresse invalide")
        self.host, self.user, self.password, self.port, self.domain = host, user, password, int(port), domain
        self.share, self.base, self.local_name = share, clean_path(base), local_name
        self.conn = None
        self.lock = threading.RLock()

    # --- connexion -----------------------------------------------------------------------------------------------------------------------------------
    def close(self) -> None:
        with self.lock:
            if self.conn is not None:
                try:
                    self.conn.close()
                except Exception:  # noqa: BLE001
                    pass
            self.conn = None

    def _c(self):
        from smb.SMBConnection import SMBConnection
        with self.lock:
            if self.conn is not None:
                return self.conn
            try:
                c = SMBConnection(self.user, self.password, self.local_name, "serveur", domain=self.domain, use_ntlm_v2=True, is_direct_tcp=True)
                ok = c.connect(self.host, self.port, timeout=CONNECT_TIMEOUT)
            except Exception as e:  # noqa: BLE001
                raise _map(e) from None
            if not ok:
                try:
                    c.close()
                except Exception:  # noqa: BLE001
                    pass
                raise SmbError("auth")
            self.conn = c
            return c

    def _do(self, fn):
        """Exécute un appel ; toute erreur de liaison referme la connexion (la suivante repartira de zéro)."""
        with self.lock:
            try:
                return fn(self._c())
            except SmbError as e:
                if e.code in ("network", "auth"):
                    self.close()
                raise
            except Exception as e:  # noqa: BLE001
                err = _map(e)
                if err.code in ("network", "protocol"):
                    self.close()
                raise err from None

    # --- navigation ----------------------------------------------------------------------------------------------------------------------------------
    def list_shares(self) -> list[dict]:
        r = self._do(lambda c: c.listShares(timeout=IO_TIMEOUT))
        return sorted(({"name": s.name, "comment": (s.comments or "")[:80]} for s in r if not s.isSpecial and not SPECIAL.search(s.name) and s.type == 0), key=lambda x: x["name"].lower())

    def list_dirs(self, share: str, path: str = "") -> list[dict]:
        p = "/" + clean_path(path)
        r = self._do(lambda c: c.listPath(share, p, timeout=IO_TIMEOUT))
        out = [{"name": f.filename, "mtime": int(f.last_write_time)} for f in r if f.isDirectory and f.filename not in (".", "..") and not f.filename.startswith(".")]
        return sorted(out, key=lambda x: x["name"].lower())

    def listing(self, rel: str) -> dict[str, int]:
        """{nom: taille} des FICHIERS d'un dossier relatif à la base (vérification de présence et de taille)."""
        p = "/" + clean_path(self._rel(rel))
        try:
            r = self._do(lambda c: c.listPath(self.share, p, timeout=IO_TIMEOUT))
        except SmbError as e:
            if e.code == "notfound":
                return {}
            raise
        return {f.filename: int(f.file_size) for f in r if not f.isDirectory}

    # --- chemins relatifs à la base ------------------------------------------------------------------------------------------------------------------
    def _rel(self, rel: str) -> str:
        return "/".join(x for x in (self.base, clean_path(rel)) if x)

    def _abs(self, rel: str) -> str:
        return "/" + self._rel(rel)

    def mkdirs(self, rel: str) -> None:
        parts = [x for x in self._rel(rel).split("/") if x]
        cur = ""
        for part in parts:
            cur += "/" + part
            try:
                self._do(lambda c, cur=cur: c.createDirectory(self.share, cur, timeout=IO_TIMEOUT))
            except SmbError as e:
                if e.code != "exists":                                  # déjà là : normal
                    raise

    # --- fichiers ------------------------------------------------------------------------------------------------------------------------------------
    def upload(self, rel: str, fileobj) -> None:
        """Envoi ATOMIQUE : écrit sous un nom temporaire puis renomme (un fichier à moitié reçu n'apparaît jamais sous son vrai nom)."""
        rel = clean_path(rel, allow_empty=False)
        d, _, name = rel.rpartition("/")
        self.mkdirs(d)
        tmp = (d + "/" if d else "") + f".{name}.{uuid.uuid4().hex[:8]}.part"
        try:
            self._do(lambda c: c.storeFile(self.share, self._abs(tmp), fileobj, timeout=IO_TIMEOUT))
            if self.stat(rel) is not None:
                self.delete(rel)
            self._do(lambda c: c.rename(self.share, self._abs(tmp), self._abs(rel), timeout=IO_TIMEOUT))
        except BaseException:
            try:
                self.delete(tmp)
            except SmbError:
                pass
            raise

    def download(self, rel: str, writer) -> None:
        """Relit un fichier vers `writer`. Une erreur levée PAR le writer (déchiffrement : fichier altéré) est renvoyée telle quelle, pas déguisée en erreur réseau."""
        guard = _Guard(writer)
        try:
            self._do(lambda c: c.retrieveFile(self.share, self._abs(clean_path(rel, allow_empty=False)), guard, timeout=IO_TIMEOUT))
        except SmbError:
            if guard.err is not None:
                raise guard.err from None
            raise

    def stat(self, rel: str) -> int | None:
        rel = clean_path(rel, allow_empty=False)
        try:
            a = self._do(lambda c: c.getAttributes(self.share, self._abs(rel), timeout=IO_TIMEOUT))
            return int(a.file_size)
        except SmbError as e:
            if e.code == "notfound":
                return None
            raise

    def delete(self, rel: str) -> None:
        try:
            self._do(lambda c: c.deleteFiles(self.share, self._abs(clean_path(rel, allow_empty=False)), timeout=IO_TIMEOUT))
        except SmbError as e:
            if e.code != "notfound":
                raise

    def probe(self) -> dict:
        """Essai complet : créer le dossier, écrire un petit fichier, le relire, le supprimer. @return {ok, free?}"""
        import io
        name = f".nvr-essai-{uuid.uuid4().hex[:8]}"
        data = b"nvr-essai-" + uuid.uuid4().bytes
        self.mkdirs("")
        self.upload(name, io.BytesIO(data))
        out = io.BytesIO()
        self.download(name, out)
        self.delete(name)
        if out.getvalue() != data:
            raise SmbError("protocol", "relecture différente de l'écriture")
        return {"ok": True, "at": datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")}
