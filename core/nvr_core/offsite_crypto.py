"""Chiffrement des fichiers AVANT envoi hors site : format en flux « NVRE1 », AES-256-GCM, construction STREAM (Hoang, Reyhanitabar, Rogaway, Vizár).

POURQUOI UN FORMAT À NOUS : la destination (un NAS ailleurs) ne doit rien pouvoir lire ni altérer sans que ce soit détecté. On n'invente aucune primitive : seulement l'assemblage
standard « une clé par fichier, des blocs numérotés authentifiés, un dernier bloc marqué ». Tout est vérifié par les tests (altération, troncature, réordonnancement, échange de fichiers).

FORMAT
  en-tête (74 octets, en clair) : « NVRE1\\n » | nonce (12) | clé du fichier enveloppée par la clé maîtresse (32+16) | préfixe de nonce de flux (4) | taille de bloc (4)
  puis des cadres : longueur du chiffré (4, BE) | drapeau (1 : 0 = données, 1 = dernier) | chiffré (AES-GCM, étiquette comprise)
  nonce d'un bloc = préfixe (4) | compteur (8) ; données additionnelles authentifiées = SHA-256(en-tête) | drapeau | chemin logique du fichier
  dernier cadre (drapeau 1) = « pied de page » JSON {chemin, taille, sha256, date} : il scelle la fin du fichier.
PROTECTIONS : un bloc modifié, retiré, dupliqué ou déplacé → étiquette invalide ; un fichier tronqué → pas de dernier cadre ; un fichier renommé / échangé avec un autre → le chemin
logique lié aux données additionnelles ne correspond plus ; une autre clé → échec ; les clés de fichier sont aléatoires (jamais réutilisées, nonces uniques).
"""
import base64
import hashlib
import json
import os
import struct
import zlib
from datetime import datetime, timezone

from cryptography.exceptions import InvalidTag
from cryptography.hazmat.primitives.ciphers.aead import AESGCM

MAGIC = b"NVRE1\n"
CHUNK = 1 << 20
HEADER_LEN = len(MAGIC) + 12 + 48 + 4 + 4


class CryptoError(Exception):
    """code court : key | format | auth | truncated | path"""

    def __init__(self, code: str, msg: str = ""):
        super().__init__(msg or code)
        self.code = code


# ---- clé maîtresse : génération, affichage lisible avec somme de contrôle ----------------------------------------------------------------------------------
def new_key() -> bytes:
    return os.urandom(32)


def encode_key(key: bytes) -> str:
    """Forme à noter : 52 caractères en groupes de 4, + 2 caractères de contrôle (une faute de frappe est détectée à la saisie)."""
    body = base64.b32encode(key).decode().rstrip("=")
    chk = base64.b32encode(struct.pack(">H", zlib.crc32(key) & 0xFFFF)).decode().rstrip("=")[:4]
    raw = body + chk
    return "NVRK-" + "-".join(raw[i:i + 4] for i in range(0, len(raw), 4))


def decode_key(text: str) -> bytes:
    t = "".join(text.upper().split()).replace("-", "")
    if t.startswith("NVRK"):
        t = t[4:]
    if len(t) != 56:
        raise CryptoError("key", "longueur de clé invalide")
    try:
        key = base64.b32decode(t[:52] + "====")
    except ValueError as e:
        raise CryptoError("key", "caractères invalides") from e
    want = base64.b32encode(struct.pack(">H", zlib.crc32(key) & 0xFFFF)).decode().rstrip("=")[:4]
    if len(key) != 32 or want != t[52:]:
        raise CryptoError("key", "clé invalide (faute de frappe ?)")
    return key


# ---- chiffrement ---------------------------------------------------------------------------------------------------------------------------------------
def _nonce(prefix: bytes, n: int) -> bytes:
    return prefix + struct.pack(">Q", n)


def _aad(hh: bytes, final: bool, path: str) -> bytes:
    return hh + (b"\x01" if final else b"\x00") + path.encode()


class EncryptingReader:
    """Objet « fichier » en lecture : lit `src` (clair) et rend le chiffré au fil de l'eau (mémoire bornée). Pour l'envoi en flux (SMB storeFile)."""

    def __init__(self, key: bytes, src, path: str, chunk: int = CHUNK):
        if len(key) != 32:
            raise CryptoError("key", "clé maîtresse de 32 octets requise")
        self.src, self.path, self.chunk = src, path, chunk
        dk, nonce, self.prefix = os.urandom(32), os.urandom(12), os.urandom(4)
        wrapped = AESGCM(key).encrypt(nonce, dk, MAGIC)
        self.header = MAGIC + nonce + wrapped + self.prefix + struct.pack(">I", chunk)
        self.hh = hashlib.sha256(self.header).digest()
        self.aes = AESGCM(dk)
        self.buf = bytearray(self.header)
        self.n, self.done = 0, False
        self.sha, self.size, self.enc_size = hashlib.sha256(), 0, 0

    def _frame(self, plain: bytes, final: bool) -> bytes:
        ct = self.aes.encrypt(_nonce(self.prefix, self.n), plain, _aad(self.hh, final, self.path))
        self.n += 1
        return struct.pack(">IB", len(ct), 1 if final else 0) + ct

    def _fill(self) -> None:
        data = b""
        while len(data) < self.chunk:
            b = self.src.read(self.chunk - len(data))
            if not b:
                break
            data += b
        if data:
            self.sha.update(data)
            self.size += len(data)
            self.buf += self._frame(data, False)
        if len(data) < self.chunk:                                   # fin de la source : pied de page scellé
            trailer = json.dumps({"path": self.path, "size": self.size, "sha256": self.sha.hexdigest(), "at": datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")}).encode()
            self.buf += self._frame(trailer, True)
            self.done = True

    def read(self, n: int = -1) -> bytes:
        while not self.done and (n < 0 or len(self.buf) < n):
            self._fill()
        out = bytes(self.buf if n < 0 else self.buf[:n])
        del self.buf[:len(out)]
        self.enc_size += len(out)
        return out

    def result(self) -> dict:
        return {"sha256": self.sha.hexdigest(), "size": self.size, "enc_size": self.enc_size}


class DecryptingWriter:
    """Objet « fichier » en écriture : reçoit le chiffré, restitue le clair à `sink` bloc par bloc et VÉRIFIE tout à la fin (`finish()`)."""

    def __init__(self, key: bytes, sink, path: str):
        self.key, self.sink, self.path = key, sink, path
        self.buf = bytearray()
        self.aes = None
        self.n, self.final, self.trailer = 0, False, None
        self.sha, self.size = hashlib.sha256(), 0

    def _header(self) -> bool:
        if len(self.buf) < HEADER_LEN:
            return False
        h = bytes(self.buf[:HEADER_LEN])
        if h[:len(MAGIC)] != MAGIC:
            raise CryptoError("format", "en-tête inconnu")
        nonce, wrapped, self.prefix = h[6:18], h[18:66], h[66:70]
        try:
            dk = AESGCM(self.key).decrypt(nonce, wrapped, MAGIC)
        except InvalidTag as e:
            raise CryptoError("key", "mauvaise clé ou en-tête altéré") from e
        self.aes, self.hh = AESGCM(dk), hashlib.sha256(h).digest()
        del self.buf[:HEADER_LEN]
        return True

    def write(self, data: bytes) -> int:
        if self.final:
            raise CryptoError("format", "données après le dernier cadre")
        self.buf += data
        if self.aes is None and not self._header():
            return len(data)
        while len(self.buf) >= 5:
            ln, flag = struct.unpack(">IB", bytes(self.buf[:5]))
            if ln < 16 or ln > CHUNK + 4096 or flag > 1:
                raise CryptoError("format", "cadre invalide")
            if len(self.buf) < 5 + ln:
                break
            ct = bytes(self.buf[5:5 + ln])
            del self.buf[:5 + ln]
            try:
                plain = self.aes.decrypt(_nonce(self.prefix, self.n), ct, _aad(self.hh, bool(flag), self.path))
            except InvalidTag as e:
                raise CryptoError("auth", f"bloc {self.n} altéré, déplacé ou fichier échangé") from e
            self.n += 1
            if flag:
                self.final, self.trailer = True, json.loads(plain)
            else:
                self.sha.update(plain)
                self.size += len(plain)
                self.sink(plain)
        return len(data)

    def finish(self) -> dict:
        if self.aes is None or not self.final or self.buf:
            raise CryptoError("truncated", "fichier tronqué ou incomplet")
        t = self.trailer
        if t.get("path") != self.path or t.get("size") != self.size or t.get("sha256") != self.sha.hexdigest():
            raise CryptoError("auth", "pied de page incohérent")
        return t


def encrypt_bytes(key: bytes, data: bytes, path: str) -> bytes:
    import io
    r = EncryptingReader(key, io.BytesIO(data), path)
    return r.read()


def decrypt_bytes(key: bytes, blob: bytes, path: str) -> bytes:
    out = bytearray()
    w = DecryptingWriter(key, out.extend, path)
    w.write(blob)
    w.finish()
    return bytes(out)
