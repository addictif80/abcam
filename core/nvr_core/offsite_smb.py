"""Destination SMB (partages réseau : ZimaOS, Synology, Windows, Samba…) : lister les partages et les dossiers, créer, envoyer et relire des fichiers en flux.

Bibliothèque : `smbprotocol` (MIT, Python pur) : SMB 2.0.2 à 3.1.1, signature, CHIFFREMENT SMB3 (obligatoire sur certains serveurs). La liste des partages n'existe pas dans cette bibliothèque :
elle est faite ici par un appel RPC « srvsvc » (NetShareEnumAll) sur le tube de IPC$, avec la même connexion sécurisée.
Les fichiers sont de toute façon chiffrés avant l'envoi (offsite_crypto) : le serveur ne voit que des blocs chiffrés. Chaque connexion a un délai (15 s) ; rien ne bloque indéfiniment.

Chaque erreur devient un code court : network | auth | share | perm | notfound | exists | full | protocol. Le détail technique (nom de l'exception, code NT) est conservé dans `SmbError.detail`
SANS adresse ni identifiant, pour le diagnostic. Jamais le texte de la bibliothèque : il peut contenir le nom d'hôte.
"""
import errno
import logging
import re
import socket
import struct
import threading
import uuid
from datetime import datetime, timezone

try:                                                      # bibliothèque OPTIONNELLE pour le service : si elle manque, seule la copie hors site est indisponible, nvr-core démarre quand même
    import smbclient
    from smbclient._io import SMBDirectoryIO
    from smbprotocol.connection import Connection
    from smbprotocol.exceptions import SMBAuthenticationError, SMBConnectionClosed, SMBException, SMBOSError, SMBResponseException, SMBUnsupportedFeature
    from smbprotocol.file_info import FileInformationClass
    from smbprotocol.open import CreateDisposition, FileAttributes, FilePipePrinterAccessMask, ImpersonationLevel, Open, ShareAccess
    from smbprotocol.session import Session
    from smbprotocol.tree import TreeConnect
    AVAILABLE = True
except Exception as _e:  # noqa: BLE001
    AVAILABLE = False

    class _Missing(Exception):
        pass
    SMBAuthenticationError = SMBConnectionClosed = SMBException = SMBOSError = SMBResponseException = SMBUnsupportedFeature = _Missing
    smbclient = SMBDirectoryIO = Connection = FileInformationClass = CreateDisposition = FileAttributes = FilePipePrinterAccessMask = ImpersonationLevel = Open = ShareAccess = Session = TreeConnect = None
    logging.getLogger("nvr.offsite.smb").warning("smbprotocol indisponible (%s) : copie hors site désactivée", type(_e).__name__)

log = logging.getLogger("nvr.offsite.smb")
CONNECT_TIMEOUT = 15
CHUNK = 1024 * 1024
BAD_COMPONENT = re.compile(r'[\\/:*?"<>|\x00-\x1f]')
STATUS = {0xC000006D: "auth", 0xC000006A: "auth", 0xC0000071: "auth", 0xC0000072: "auth", 0xC0000234: "auth", 0xC000015B: "auth",   # logon failure, mot de passe, compte expiré/désactivé/verrouillé
          0xC00000CC: "share", 0xC0000022: "perm", 0xC0000043: "perm", 0xC00000D0: "perm", 0xC000009A: "perm", 0xC00000BA: "perm",
          0xC0000034: "notfound", 0xC000003A: "notfound", 0xC0000225: "notfound", 0xC0000035: "exists", 0xC000007F: "full", 0xC0000044: "full", 0xC00000A1: "full"}


class SmbError(Exception):
    def __init__(self, code: str, detail: str = ""):
        super().__init__(code)
        self.code, self.detail = code, detail


class _Foreign(Exception):
    """Erreur venue de NOTRE côté (lecture du fichier local, déchiffrement) pendant un transfert : relancée telle quelle, jamais prise pour une panne réseau."""

    def __init__(self, err: BaseException):
        super().__init__(str(err))
        self.err = err


def clean_path(p: str, allow_empty: bool = True) -> str:
    """Chemin relatif propre, avec « / » : refuse « .. », les chemins absolus, les caractères interdits par Windows."""
    parts = [c for c in (p or "").replace("\\", "/").split("/") if c not in ("", ".")]
    for c in parts:
        if c == ".." or BAD_COMPONENT.search(c) or len(c) > 200 or c.endswith((" ", ".")):
            raise SmbError("protocol", f"nom de dossier invalide : {c[:40]!r}")
    if not parts and not allow_empty:
        raise SmbError("protocol", "chemin vide")
    return "/".join(parts)


def _status_of(e: BaseException) -> int | None:
    s = getattr(e, "ntstatus", None) if isinstance(e, SMBOSError) else getattr(e, "status", None)
    return int(s) & 0xFFFFFFFF if isinstance(s, int) else None


def _map(e: BaseException) -> SmbError:
    """Code court + détail technique SANS donnée sensible (nom de classe et code NT seulement)."""
    if isinstance(e, SmbError):
        return e
    st = _status_of(e)
    detail = type(e).__name__ + (f" 0x{st:08X}" if st is not None else "")
    if isinstance(e, SMBAuthenticationError):
        return SmbError("auth", detail)
    if st in STATUS:
        return SmbError(STATUS[st], detail)
    if isinstance(e, SMBOSError):
        if e.errno == errno.ENOENT:
            return SmbError("notfound", detail)
        if e.errno == errno.EEXIST:
            return SmbError("exists", detail)
        if e.errno in (errno.EACCES, errno.EPERM):
            return SmbError("perm", detail)
        if e.errno == errno.ENOSPC:
            return SmbError("full", detail)
        return SmbError("protocol", detail)
    if isinstance(e, SMBUnsupportedFeature):
        return SmbError("protocol", detail + " (fonction SMB non prise en charge)")
    if isinstance(e, (SMBConnectionClosed, socket.timeout, TimeoutError, ConnectionError, OSError, EOFError)) or (isinstance(e, ValueError) and str(e).startswith("Failed to connect")):
        return SmbError("network", detail)
    if isinstance(e, SMBException):
        # Échec de session sans état précis : le plus souvent des identifiants refusés ou un chiffrement/une signature que le serveur impose.
        msg = str(e).lower()
        return SmbError("auth" if "logon" in msg or "password" in msg or "credential" in msg or "authentication" in msg else "protocol", detail)
    return SmbError("protocol", detail)


# ---------------------------------------------------------------- liste des partages : RPC srvsvc / NetShareEnumAll -------------------------------------------------------------
_SRVSVC = uuid.UUID("4b324fc8-1670-01d3-1278-5a47bf6ee188").bytes_le
_NDR = uuid.UUID("8a885d04-1ceb-11c9-9fe8-08002b104860").bytes_le


def _pdu(ptype: int, body: bytes, call_id: int) -> bytes:
    return struct.pack("<BBBB4BHHI", 5, 0, ptype, 3, 0x10, 0, 0, 0, 16 + len(body), 0, call_id) + body


def _rpc_bind() -> bytes:
    ctx = struct.pack("<HBB", 0, 1, 0) + _SRVSVC + struct.pack("<HH", 3, 0) + _NDR + struct.pack("<HH", 2, 0)
    return _pdu(11, struct.pack("<HHIB3x", 4280, 4280, 0, 1) + ctx, 1)


def _ndr_str(s: str) -> bytes:
    raw = (s + "\x00").encode("utf-16-le")
    n = len(raw) // 2
    return struct.pack("<III", n, 0, n) + raw + (b"\x00\x00" if len(raw) % 4 else b"")


def _rpc_enum_request(server: str) -> bytes:
    stub = struct.pack("<I", 0x00020000) + _ndr_str("\\\\" + server)                       # ServerName (pointeur unique)
    stub += struct.pack("<III", 1, 1, 0x00020004) + struct.pack("<II", 0, 0)                 # niveau 1, conteneur vide (EntriesRead = 0, Buffer = NULL)
    stub += struct.pack("<I", 0xFFFFFFFF) + struct.pack("<II", 0x00020008, 0)                # taille maximale, ResumeHandle
    return _pdu(0, struct.pack("<IHH", len(stub), 0, 15) + stub, 2)                          # opération 15 = NetrShareEnumAll


def _rpc_parse_shares(stub: bytes) -> list[dict]:
    pos = 0

    def u32() -> int:
        nonlocal pos
        if pos + 4 > len(stub):
            raise SmbError("protocol", "réponse RPC tronquée")
        v = struct.unpack_from("<I", stub, pos)[0]
        pos += 4
        return v

    def string() -> str:
        nonlocal pos
        u32(); u32(); n = u32()                                                               # max, décalage, longueur
        if n > 4096 or pos + n * 2 > len(stub):
            raise SmbError("protocol", "chaîne RPC invalide")
        s = stub[pos:pos + n * 2].decode("utf-16-le", "replace").rstrip("\x00")
        pos += n * 2
        pos = (pos + 3) & ~3
        return s

    u32(); u32(); u32()                                                                       # niveau, union, pointeur
    entries = u32(); u32()                                                                    # EntriesRead, pointeur du tableau
    if entries == 0:
        return []
    if entries > 2000:
        raise SmbError("protocol", "trop de partages")
    u32()                                                                                     # nombre maximal
    heads = [(u32(), u32(), u32()) for _ in range(entries)]                                   # (pointeur du nom, type, pointeur du commentaire)
    out = []
    for name_ptr, typ, rem_ptr in heads:
        name = string() if name_ptr else ""
        rem = string() if rem_ptr else ""
        out.append({"name": name, "comment": rem[:80], "type": typ})
    return out


def _list_shares_rpc(host: str, port: int, user: str, password: str) -> list[dict]:
    conn = sess = tree = pipe = None
    try:
        conn = Connection(uuid.uuid4(), host, port, require_signing=True)
        conn.connect(timeout=CONNECT_TIMEOUT)
        sess = Session(conn, username=user, password=password, require_encryption=False)
        sess.connect()
        tree = TreeConnect(sess, rf"\\{host}\IPC$")
        tree.connect()
        pipe = Open(tree, "srvsvc")
        pipe.create(ImpersonationLevel.Impersonation, FilePipePrinterAccessMask.GENERIC_READ | FilePipePrinterAccessMask.GENERIC_WRITE, 0,
                    ShareAccess.FILE_SHARE_READ | ShareAccess.FILE_SHARE_WRITE, CreateDisposition.FILE_OPEN, 0)
        pipe.write(_rpc_bind(), 0)
        ack = bytes(pipe.read(0, 4096))
        if len(ack) < 28 or ack[2] != 12:
            raise SmbError("protocol", "liaison RPC refusée (srvsvc)")
        pipe.write(_rpc_enum_request(host), 0)
        stub, frags = b"", 0
        while True:
            frag = bytes(pipe.read(0, 65536))
            frags += 1
            if len(frag) < 24 or frag[2] == 3:
                raise SmbError("protocol", "erreur RPC (srvsvc)")
            if frag[2] != 2:
                raise SmbError("protocol", "réponse RPC inattendue")
            stub += frag[24:]
            if frag[3] & 0x02 or frags >= 16:
                break
        shares = _rpc_parse_shares(stub)
        return [{"name": s["name"], "comment": s["comment"]} for s in shares if (s["type"] & 0xFFFF) == 0 and not s["type"] & 0x80000000 and not s["name"].endswith("$") and s["name"]]
    finally:
        for closer in (lambda: pipe and pipe.close(False), lambda: tree and tree.disconnect(), lambda: sess and sess.disconnect(), lambda: conn and conn.disconnect()):
            try:
                closer()
            except Exception:  # noqa: BLE001 — fermeture au mieux
                pass


class SmbDest:
    def __init__(self, host: str, user: str, password: str, port: int = 445, share: str | None = None, base: str = "", domain: str = "", local_name: str = "nvr"):
        if not AVAILABLE:
            raise SmbError("protocol", "bibliotheque smbprotocol absente : relancez install.sh")
        if not re.fullmatch(r"[A-Za-z0-9._\-]{1,253}", host or ""):
            raise SmbError("protocol", "adresse invalide")
        self.host, self.user, self.password, self.port = host, user, password, int(port)
        self.share, self.base = share, clean_path(base)
        self.lock = threading.RLock()
        self._cache: dict = {}                                                # connexions propres à cette destination (jamais partagées avec une autre)

    # --- connexion -----------------------------------------------------------------------------------------------------------------------------------
    def close(self) -> None:
        with self.lock:
            try:
                smbclient.reset_connection_cache(fail_on_error=False, connection_cache=self._cache)
            except Exception:  # noqa: BLE001
                pass
            self._cache = {}

    def _kw(self) -> dict:
        return {"username": self.user, "password": self.password, "port": self.port, "connection_timeout": CONNECT_TIMEOUT, "connection_cache": self._cache}

    def _do(self, fn):
        """Exécute un appel ; une panne de liaison referme les connexions (la suivante repartira de zéro). Une erreur de NOTRE côté est relancée telle quelle."""
        with self.lock:
            try:
                return fn()
            except _Foreign as f:
                raise f.err from None
            except SmbError as e:
                if e.code in ("network", "auth", "protocol"):
                    self.close()
                raise
            except Exception as e:  # noqa: BLE001
                err = _map(e)
                if err.code in ("network", "protocol", "auth"):
                    self.close()
                raise err from None

    # --- chemins -------------------------------------------------------------------------------------------------------------------------------------
    def _unc(self, share: str, rel: str = "") -> str:
        p = "\\".join(x for x in (clean_path(rel).replace("/", "\\"),) if x)
        return rf"\\{self.host}\{share}" + ("\\" + p if p else "")

    def _rel(self, rel: str) -> str:
        return "/".join(x for x in (self.base, clean_path(rel)) if x)

    def _path(self, rel: str) -> str:
        assert self.share, "partage non choisi"
        return self._unc(self.share, self._rel(rel))

    # --- navigation ----------------------------------------------------------------------------------------------------------------------------------
    def list_shares(self) -> list[dict]:
        r = self._do(lambda: _list_shares_rpc(self.host, self.port, self.user, self.password))
        return sorted(({"name": s["name"], "comment": s["comment"]} for s in r), key=lambda x: x["name"].lower())

    def _scan(self, path: str) -> list[tuple[str, bool, int]]:
        """[(nom, est_un_dossier, taille)] d'un dossier. Lit directement la liste du serveur : aucun appel supplémentaire par entrée (et aucune connexion « oubliée » hors de notre pool)."""
        out = []
        with SMBDirectoryIO(path, share_access="rwd", **self._kw()) as fd:
            for info in fd.query_directory("*", FileInformationClass.FILE_ID_FULL_DIRECTORY_INFORMATION):
                name = info["file_name"].get_value().decode("utf-16-le")
                if name in (".", ".."):
                    continue
                out.append((name, bool(info["file_attributes"].get_value() & FileAttributes.FILE_ATTRIBUTE_DIRECTORY), int(info["end_of_file"].get_value())))
        return out

    def list_dirs(self, share: str, path: str = "") -> list[dict]:
        r = self._do(lambda: self._scan(self._unc(share, path)))
        return sorted(({"name": n, "mtime": 0} for n, is_dir, _ in r if is_dir and not n.startswith(".")), key=lambda x: x["name"].lower())

    def listing(self, rel: str) -> dict[str, int]:
        """{nom: taille} des FICHIERS d'un dossier relatif à la base (vérification de présence et de taille)."""
        try:
            return {n: size for n, is_dir, size in self._do(lambda: self._scan(self._path(rel))) if not is_dir}
        except SmbError as e:
            if e.code == "notfound":
                return {}
            raise

    def mkdirs(self, rel: str) -> None:
        self._do(lambda: smbclient.makedirs(self._path(rel), exist_ok=True, **self._kw()))

    # --- fichiers ------------------------------------------------------------------------------------------------------------------------------------
    def upload(self, rel: str, fileobj) -> None:
        """Envoi ATOMIQUE : écrit sous un nom temporaire puis remplace (un fichier à moitié reçu n'apparaît jamais sous son vrai nom)."""
        rel = clean_path(rel, allow_empty=False)
        d, _, name = rel.rpartition("/")
        self.mkdirs(d)
        tmp = (d + "/" if d else "") + f".{name}.{uuid.uuid4().hex[:8]}.part"

        def go():
            with smbclient.open_file(self._path(tmp), mode="wb", share_access="", **self._kw()) as f:
                while True:
                    try:
                        b = fileobj.read(CHUNK)
                    except BaseException as e:  # noqa: BLE001 — lecture locale / chiffrement : pas une panne réseau
                        raise _Foreign(e) from None
                    if not b:
                        break
                    f.write(b)
            if self._stat_raw(rel) is not None:                                # remplacement : l'ancien est supprimé juste avant le renommage
                smbclient.remove(self._path(rel), **self._kw())
            smbclient.rename(self._path(tmp), self._path(rel), **self._kw())
        try:
            self._do(go)
        except BaseException:
            try:
                self.delete(tmp)
            except SmbError:
                pass
            raise

    def download(self, rel: str, writer) -> None:
        """Relit un fichier vers `writer`. Une erreur levée PAR le writer (déchiffrement : fichier altéré) est renvoyée telle quelle, pas déguisée en erreur réseau."""
        def go():
            with smbclient.open_file(self._path(clean_path(rel, allow_empty=False)), mode="rb", **self._kw()) as f:
                while True:
                    b = f.read(CHUNK)
                    if not b:
                        break
                    try:
                        writer.write(b)
                    except BaseException as e:  # noqa: BLE001
                        raise _Foreign(e) from None
        self._do(go)

    def _stat_raw(self, rel: str) -> int | None:
        """Taille, ou None si absent (appelé depuis un transfert déjà sous verrou)."""
        try:
            return int(smbclient.stat(self._path(rel), **self._kw()).st_size)
        except SMBOSError as e:
            if e.errno == errno.ENOENT or _status_of(e) in (0xC0000034, 0xC000003A):
                return None
            raise

    def stat(self, rel: str) -> int | None:
        return self._do(lambda: self._stat_raw(clean_path(rel, allow_empty=False)))

    def delete(self, rel: str) -> None:
        try:
            self._do(lambda: smbclient.remove(self._path(clean_path(rel, allow_empty=False)), **self._kw()))
        except SmbError as e:
            if e.code != "notfound":
                raise

    def probe(self) -> dict:
        """Essai complet : créer le dossier, écrire un petit fichier, le relire, le supprimer."""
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
