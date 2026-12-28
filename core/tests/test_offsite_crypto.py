"""Chiffrement hors site : aller-retour, flux, et TOUTES les altérations détectées."""
import hashlib
import io
import os
import struct

import pytest

from nvr_core import offsite_crypto as oc
from nvr_core.offsite_crypto import CryptoError, DecryptingWriter, EncryptingReader, decrypt_bytes, encrypt_bytes

K = bytes.fromhex("01" * 32)
P = "ev/cam1/20261201T100000Z_1.mp4"


@pytest.mark.parametrize("n", [0, 1, 1000, oc.CHUNK - 1, oc.CHUNK, oc.CHUNK + 1, 3 * oc.CHUNK, 3 * oc.CHUNK + 17])
def test_aller_retour_toutes_tailles(n):
    data = os.urandom(n)
    blob = encrypt_bytes(K, data, P)
    assert decrypt_bytes(K, blob, P) == data
    assert data[:64] not in blob or n < 64                                                   # rien du clair dans le chiffré


def test_chiffre_different_a_chaque_fois_et_cles_de_fichier_distinctes():
    a, b = encrypt_bytes(K, b"meme contenu", P), encrypt_bytes(K, b"meme contenu", P)
    assert a != b and a[:6] == oc.MAGIC and a[18:66] != b[18:66]


def test_lecture_en_flux_memoire_bornee_et_resultat():
    data = os.urandom(5 * oc.CHUNK + 123)
    r = EncryptingReader(K, io.BytesIO(data), P)
    out, peak = bytearray(), 0
    while True:
        c = r.read(64 * 1024)
        if not c:
            break
        out += c
        peak = max(peak, len(r.buf))
    assert peak < 2 * oc.CHUNK + 4096                                                         # jamais plus d'un bloc en mémoire côté tampon
    res = r.result()
    assert res["sha256"] == hashlib.sha256(data).hexdigest() and res["size"] == len(data) and res["enc_size"] == len(out)
    sink = bytearray()
    w = DecryptingWriter(K, sink.extend, P)
    for i in range(0, len(out), 7001):                                                       # découpage arbitraire à la réception
        w.write(bytes(out[i:i + 7001]))
    t = w.finish()
    assert bytes(sink) == data and t["sha256"] == res["sha256"] and t["path"] == P and t["size"] == len(data)


def test_un_octet_modifie_n_importe_ou_est_detecte():
    blob = bytearray(encrypt_bytes(K, os.urandom(2 * oc.CHUNK + 50), P))
    for pos in (3, 20, 70, 80, len(blob) // 2, len(blob) - 30, len(blob) - 1):
        b = bytearray(blob)
        b[pos] ^= 0x01
        with pytest.raises(CryptoError):
            decrypt_bytes(K, bytes(b), P)


def test_troncature_detectee_meme_pile_sur_une_frontiere_de_bloc():
    data = os.urandom(3 * oc.CHUNK)
    blob = encrypt_bytes(K, data, P)
    frame = oc.HEADER_LEN
    ends = []
    while frame < len(blob):
        ln = struct.unpack(">I", blob[frame:frame + 4])[0]
        frame += 5 + ln
        ends.append(frame)
    for cut in [oc.HEADER_LEN, ends[0], ends[1], ends[2], len(blob) - 1]:                   # coupure nette entre deux blocs, ou presque à la fin
        with pytest.raises(CryptoError) as e:
            decrypt_bytes(K, blob[:cut], P)
        assert e.value.code in ("truncated", "format", "auth")


def test_blocs_reordonnes_ou_dupliques_detectes():
    blob = encrypt_bytes(K, os.urandom(3 * oc.CHUNK), P)
    frames, pos = [], oc.HEADER_LEN
    while pos < len(blob):
        ln = struct.unpack(">I", blob[pos:pos + 4])[0]
        frames.append(blob[pos:pos + 5 + ln])
        pos += 5 + ln
    hdr = blob[:oc.HEADER_LEN]
    with pytest.raises(CryptoError):
        decrypt_bytes(K, hdr + frames[1] + frames[0] + b"".join(frames[2:]), P)
    with pytest.raises(CryptoError):
        decrypt_bytes(K, hdr + frames[0] + frames[0] + b"".join(frames[1:]), P)
    with pytest.raises(CryptoError):
        decrypt_bytes(K, hdr + b"".join(frames[:2]) + frames[-1], P)                      # bloc de données retiré
    with pytest.raises(CryptoError):
        decrypt_bytes(K, blob + frames[0], P)                                             # données ajoutées après la fin


def test_fichier_echange_ou_renomme_detecte():
    a = encrypt_bytes(K, b"video A", "ev/cam1/A.mp4")
    assert decrypt_bytes(K, a, "ev/cam1/A.mp4") == b"video A"
    with pytest.raises(CryptoError):
        decrypt_bytes(K, a, "ev/cam1/B.mp4")                                                 # le contenu de A présenté comme B


def test_mauvaise_cle_et_format_inconnu():
    blob = encrypt_bytes(K, b"x" * 100, P)
    with pytest.raises(CryptoError) as e:
        decrypt_bytes(bytes.fromhex("02" * 32), blob, P)
    assert e.value.code == "key"
    with pytest.raises(CryptoError) as e:
        decrypt_bytes(K, b"PAS DU TOUT UN FICHIER NVR" * 5, P)
    assert e.value.code == "format"
    with pytest.raises(CryptoError):
        EncryptingReader(b"court", io.BytesIO(b""), P)


def test_cle_lisible_avec_controle():
    k = oc.new_key()
    t = oc.encode_key(k)
    assert t.startswith("NVRK-") and oc.decode_key(t) == k and oc.decode_key(t.lower().replace("-", " ")) == k
    assert t != oc.encode_key(oc.new_key())
    bad = t[:-1] + ("A" if t[-1] != "A" else "B")
    for s in (bad, t[:-5], "", "NVRK-AAAA", t.replace(t[6], "1", 1) if t[6] != "1" else t.replace(t[6], "2", 1)):
        with pytest.raises(CryptoError):
            oc.decode_key(s)


def test_nonces_uniques_sur_un_gros_fichier():
    seen = set()
    r = EncryptingReader(K, io.BytesIO(os.urandom(8 * oc.CHUNK)), P)
    r.read()
    assert r.n == 9                                                                           # 8 blocs de données + le pied de page
    assert len({oc._nonce(r.prefix, i) for i in range(r.n)}) == 9
