"""Destination SMB : contre un VRAI serveur Samba local."""
import io
import os
import threading

import pytest

from nvr_core import offsite_crypto as oc
from nvr_core.offsite_smb import SmbDest, SmbError, clean_path


def dest(smb, share="sauvegardes", base="nvr", **kw):
    return SmbDest(smb["host"], kw.pop("user", smb["user"]), kw.pop("password", smb["password"]), port=smb["port"], share=share, base=base)


def test_partages_visibles_sans_les_speciaux_ni_les_masques(smb_server):
    names = [s["name"] for s in dest(smb_server).list_shares()]
    assert names == ["autre", "sauvegardes"]                                              # ni IPC$, ni « prive » (non listé)


def test_navigation_dans_les_dossiers(smb_server):
    d = dest(smb_server, base="")
    share1 = smb_server["dir"] / "share1"
    (share1 / "Videos" / "2026").mkdir(parents=True)
    (share1 / "Zeta").mkdir()
    (share1 / ".cache").mkdir()
    (share1 / "fichier.txt").write_text("x")
    os.system(f"chown -R nvrtest {share1}")
    names = [x["name"] for x in d.list_dirs("sauvegardes")]                                     # (le serveur de test est partagé avec d'autres tests : on vérifie ce qui nous concerne)
    assert "Videos" in names and "Zeta" in names and ".cache" not in names and "fichier.txt" not in names     # dossiers seulement, sans les cachés
    assert names == sorted(names, key=str.lower)                                                # triés
    assert [x["name"] for x in d.list_dirs("sauvegardes", "Videos")] == ["2026"]
    with pytest.raises(SmbError) as e:
        d.list_dirs("sauvegardes", "n-existe-pas")
    assert e.value.code == "notfound"
    with pytest.raises(SmbError) as e:
        d.list_dirs("partage-inconnu")
    assert e.value.code in ("share", "notfound", "protocol")


def test_authentification_refusee_et_reseau(smb_server):
    with pytest.raises(SmbError) as e:
        SmbDest(smb_server["host"], "nvrtest", "mauvais", port=smb_server["port"]).list_shares()
    assert e.value.code == "auth"
    with pytest.raises(SmbError) as e:
        SmbDest(smb_server["host"], "inconnu", "x", port=smb_server["port"]).list_shares()
    assert e.value.code == "auth"
    with pytest.raises(SmbError) as e:
        SmbDest("127.0.0.1", "u", "p", port=1).list_shares()
    assert e.value.code == "network"
    for bad in ("", "hôte avec espaces", "a" * 300, "x;rm -rf"):
        with pytest.raises(SmbError):
            SmbDest(bad, "u", "p")


def test_envoi_atomique_relecture_stat_suppression(smb_server):
    d = dest(smb_server)
    data = os.urandom(3 * 1024 * 1024 + 7)
    d.upload("ev/cam1/a.mp4.enc", io.BytesIO(data))
    assert d.stat("ev/cam1/a.mp4.enc") == len(data) and d.stat("ev/cam1/absent") is None
    out = io.BytesIO()
    d.download("ev/cam1/a.mp4.enc", out)
    assert out.getvalue() == data
    assert d.listing("ev/cam1") == {"a.mp4.enc": len(data)}                                   # pas de fichier temporaire qui traîne
    d.upload("ev/cam1/a.mp4.enc", io.BytesIO(b"remplace"))                                    # ré-envoi : remplace proprement
    assert d.stat("ev/cam1/a.mp4.enc") == 8
    d.delete("ev/cam1/a.mp4.enc"); d.delete("ev/cam1/a.mp4.enc")                              # idempotent
    assert d.stat("ev/cam1/a.mp4.enc") is None


def test_envoi_interrompu_ne_laisse_ni_fichier_ni_temporaire(smb_server):
    d = dest(smb_server)
    class Boom(io.BytesIO):
        n = 0
        def read(self, k=-1):
            Boom.n += 1
            if Boom.n > 3:
                raise OSError("coupure")
            return os.urandom(65536)
    with pytest.raises(OSError):                                                              # erreur de lecture LOCALE : relancée telle quelle (pas une panne du serveur)
        d.upload("ev/cam1/coupe.enc", Boom())
    assert d.stat("ev/cam1/coupe.enc") is None
    assert not [n for n in d.listing("ev/cam1") if n.endswith(".part")]


def test_chiffre_de_bout_en_bout_le_serveur_ne_voit_que_du_chiffre(smb_server):
    d = dest(smb_server)
    K = oc.new_key()
    plain = os.urandom(2 * oc.CHUNK + 99)
    r = oc.EncryptingReader(K, io.BytesIO(plain), "ev/cam1/v.mp4")
    d.upload("ev/cam1/v.mp4.enc", r)
    res = r.result()
    assert d.stat("ev/cam1/v.mp4.enc") == res["enc_size"]
    on_disk = (smb_server["dir"] / "share1" / "nvr" / "ev/cam1/v.mp4.enc").read_bytes()
    assert plain[:4096] not in on_disk and on_disk[:6] == oc.MAGIC                           # ce que le NAS stocke
    out = bytearray()
    w = oc.DecryptingWriter(K, out.extend, "ev/cam1/v.mp4")
    d.download("ev/cam1/v.mp4.enc", w)
    w.finish()
    assert bytes(out) == plain
    # altération côté serveur distant : détectée à la relecture
    p = smb_server["dir"] / "share1" / "nvr" / "ev/cam1/v.mp4.enc"
    b = bytearray(p.read_bytes()); b[len(b) // 2] ^= 1; p.write_bytes(bytes(b))
    w2 = oc.DecryptingWriter(K, lambda x: None, "ev/cam1/v.mp4")
    with pytest.raises(oc.CryptoError):
        d.download("ev/cam1/v.mp4.enc", w2)
        w2.finish()


def test_essai_complet_probe_et_chemins_dangereux(smb_server):
    assert dest(smb_server, base="essai/profond").probe()["ok"] is True
    for bad in ("../x", "a/../../b", "a/b:c", "a\\..\\b", "a/ /b ", "x" * 300):
        with pytest.raises(SmbError):
            clean_path(bad)
    assert clean_path("/a//b/./c/") == "a/b/c" and clean_path("") == "" and clean_path("a\\b") == "a/b"
    with pytest.raises(SmbError):
        clean_path("", allow_empty=False)


def test_acces_concurrents_sans_melange(smb_server):
    d = dest(smb_server)
    errs = []
    def work(i):
        try:
            d.upload(f"conc/f{i}.bin", io.BytesIO(os.urandom(1000) + bytes([i])))
        except Exception as e:  # noqa: BLE001
            errs.append(e)
    ts = [threading.Thread(target=work, args=(i,)) for i in range(6)]
    [t.start() for t in ts]; [t.join() for t in ts]
    assert not errs and sorted(d.listing("conc")) == [f"f{i}.bin" for i in range(6)]


def test_reconnexion_apres_coupure(smb_server):
    d = dest(smb_server)
    d.upload("re/a", io.BytesIO(b"1"))
    for c in list(d._cache.values()):                                                         # coupure brutale de la liaison
        c.transport._sock.shutdown(__import__("socket").SHUT_RDWR)
    with pytest.raises(SmbError) as e:
        d.stat("re/a")
    assert e.value.code in ("network", "protocol")
    assert d.stat("re/a") == 1                                                                # la tentative suivante repart d'une connexion neuve


@pytest.mark.parametrize("extra", ["server min protocol = SMB3", "smb encrypt = required", "server signing = mandatory", "server min protocol = SMB3_11\n   smb encrypt = required"])
def test_serveurs_stricts_smb3_chiffrement_signature(smb_strict, extra):
    """Cas réel d'un NAS récent (ZimaOS, Synology…) : SMB3 imposé, chiffrement ou signature obligatoires. Les anciens clients SMB échouaient ici (« réponse inattendue »)."""
    srv = smb_strict(extra)
    d = dest(srv)
    assert [s["name"] for s in d.list_shares()] == ["autre", "sauvegardes"]                      # liste des partages (RPC) sur la liaison SMB3 / chiffrée
    (srv["dir"] / "share1" / "Videos").mkdir()
    os.system(f"chown -R nvrtest {srv['dir']}/share1")
    assert "Videos" in [x["name"] for x in d.list_dirs("sauvegardes")]
    K = oc.new_key()
    plain = os.urandom(2 * oc.CHUNK + 5)
    r = oc.EncryptingReader(K, io.BytesIO(plain), "vol/ev/a.mp4")
    d.upload("vol/ev/a.mp4.enc", r)
    assert d.stat("vol/ev/a.mp4.enc") == r.result()["enc_size"] and d.listing("vol/ev") == {"a.mp4.enc": r.result()["enc_size"]}
    out = bytearray()
    w = oc.DecryptingWriter(K, out.extend, "vol/ev/a.mp4")
    d.download("vol/ev/a.mp4.enc", w)
    w.finish()
    assert bytes(out) == plain
    assert d.probe()["ok"]
    with pytest.raises(SmbError) as e:
        dest(srv, password="mauvais").list_shares()
    assert e.value.code == "auth" and "LogonFailure" in e.value.detail                           # le détail technique aide au diagnostic, sans secret
    with pytest.raises(SmbError) as e:
        dest(srv, user="inconnu").list_dirs("sauvegardes")
    assert e.value.code == "auth"


def test_detail_technique_sans_donnee_sensible(smb_server):
    with pytest.raises(SmbError) as e:
        SmbDest(smb_server["host"], "nvrtest", "Mot-De-Passe-Secret-9", port=smb_server["port"]).list_shares()
    blob = e.value.code + e.value.detail
    assert "Mot-De-Passe-Secret-9" not in blob and "127.0.0.1" not in blob and "nvrtest" not in blob
    with pytest.raises(SmbError) as e:
        dest(smb_server, share="sauvegardes").list_dirs("partage-qui-n-existe-pas")
    assert e.value.code in ("share", "notfound") and "127.0.0.1" not in e.value.detail
