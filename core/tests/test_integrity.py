"""Journal d'intégrité chaîné et signé : un fichier modifié, une ligne retirée / modifiée / insérée, un fichier disparu sans trace sont TOUS détectés ; les purges légitimes non."""
import os
import random
from datetime import datetime, timedelta, timezone
from pathlib import Path

import pytest

from nvr_core import integrity
from nvr_core.db import to_db
from nvr_core.integrity import GENESIS, Integrity, load_key
from nvr_core.retention import purge_expired

KEY = bytes.fromhex("11" * 32)


@pytest.fixture
def vol(tmp_path):
    root = tmp_path / "nvr"
    (root / "rec" / "cam1").mkdir(parents=True)
    (root / "ev" / "cam1").mkdir(parents=True)
    (root / ".nvr-volume").write_text("x")
    yield root
    integrity.install(None)


def put(root, rel, data):
    p = root / rel
    p.parent.mkdir(parents=True, exist_ok=True)
    p.write_bytes(data)
    return p


def mk(db, vol):
    i = Integrity(db, str(vol), KEY)
    integrity.install(i)
    return i


def test_chaine_ecriture_et_verification(db, vol):
    i = mk(db, vol)
    for n in range(5):
        put(vol, f"rec/cam1/s{n}.mp4", os.urandom(2048))
        integrity.record("segment", f"rec/cam1/s{n}.mp4")
    r = i.verify_chain()
    assert r == {"ok": True, "rows": 5, "break_at": None, "reason": None}
    first = db.one("SELECT prev_mac FROM integrity_log ORDER BY id LIMIT 1")
    assert first["prev_mac"] == GENESIS
    rows = db.query("SELECT prev_mac, mac FROM integrity_log ORDER BY id")
    assert all(rows[k]["prev_mac"] == rows[k - 1]["mac"] for k in range(1, 5))                 # chaînées
    assert i.verify_files() == {"checked": 5, "mismatched": [], "missing": [], "tracked": 5}


def test_fichier_modifie_ou_remplace_ou_tronque_detecte(db, vol):
    i = mk(db, vol)
    for n in range(4):
        put(vol, f"rec/cam1/s{n}.mp4", os.urandom(4096))
        integrity.record("segment", f"rec/cam1/s{n}.mp4")
    p = vol / "rec/cam1/s1.mp4"
    b = bytearray(p.read_bytes()); b[100] ^= 0xFF; p.write_bytes(bytes(b))                                  # un octet change (même taille)
    (vol / "rec/cam1/s2.mp4").write_bytes(os.urandom(100))                                                  # remplacé par autre chose
    (vol / "rec/cam1/s3.mp4").write_bytes((vol / "rec/cam1/s3.mp4").read_bytes()[:2000])                    # tronqué
    r = i.verify_files()
    assert sorted(r["mismatched"]) == ["rec/cam1/s1.mp4", "rec/cam1/s2.mp4", "rec/cam1/s3.mp4"] and r["missing"] == [] and r["checked"] == 4


def test_fichier_disparu_sans_trace_signale_mais_purge_legitime_non(db, vol):
    i = mk(db, vol)
    for n in range(3):
        put(vol, f"rec/cam1/s{n}.mp4", os.urandom(512))
        integrity.record("segment", f"rec/cam1/s{n}.mp4")
    (vol / "rec/cam1/s0.mp4").unlink()                                                                      # suppression à la main
    assert i.verify_files()["missing"] == ["rec/cam1/s0.mp4"]
    old = datetime.now(timezone.utc) - timedelta(days=30)
    db.execute("INSERT INTO segments (camera_id, start_at, end_at, path, size, has_audio, locked) VALUES (1, ?, ?, ?, 512, 0, 0)", (to_db(old), to_db(old + timedelta(seconds=60)), "rec/cam1/s1.mp4"))
    purge_expired(db, str(vol), datetime.now(timezone.utc), 7, require_mount=False)                         # la rétention supprime s1
    r = i.verify_files()
    assert "rec/cam1/s1.mp4" not in r["missing"] and r["missing"] == ["rec/cam1/s0.mp4"] and r["tracked"] == 2
    assert db.one("SELECT kind FROM integrity_log WHERE path = 'rec/cam1/s1.mp4' ORDER BY id DESC LIMIT 1")["kind"] == "deleted"
    assert i.verify_chain()["ok"] is True


def test_journal_modifie_retire_insere_reordonne_detecte(db, vol):
    i = mk(db, vol)
    for n in range(6):
        put(vol, f"rec/cam1/s{n}.mp4", os.urandom(256))
        integrity.record("segment", f"rec/cam1/s{n}.mp4")
    ids = [r["id"] for r in db.query("SELECT id FROM integrity_log ORDER BY id")]
    # 1. empreinte remplacée dans la base (pour couvrir la modification d'un fichier)
    orig = db.one("SELECT sha256 FROM integrity_log WHERE id = ?", (ids[2],))["sha256"]
    db.execute("UPDATE integrity_log SET sha256 = ? WHERE id = ?", ("0" * 64, ids[2]))
    r = i.verify_chain()
    assert r["ok"] is False and r["break_at"] == ids[2] and "modifiée" in r["reason"]
    db.execute("UPDATE integrity_log SET sha256 = ? WHERE id = ?", (orig, ids[2]))
    # 2. ligne retirée
    j = Integrity(db, str(vol), KEY)
    snap = db.one("SELECT * FROM integrity_log WHERE id = ?", (ids[3],))
    db.execute("DELETE FROM integrity_log WHERE id = ?", (ids[3],))
    r = j.verify_chain()
    assert r["ok"] is False and r["break_at"] == ids[4] and "retirée" in r["reason"]
    # 3. fausse ligne insérée sans la clé : ses codes ne peuvent pas être corrects
    db.execute("INSERT INTO integrity_log (id, created_at, kind, path, sha256, size, prev_mac, mac) VALUES (?,?,?,?,?,?,?,?)", (ids[3], snap["created_at"], "segment", "rec/cam1/faux.mp4", "a" * 64, 1, snap["prev_mac"], "b" * 64))
    r = j.verify_chain()
    assert r["ok"] is False and r["break_at"] == ids[3]
    # 4. mauvaise clé : tout est faux
    assert Integrity(db, str(vol), bytes.fromhex("22" * 32)).verify_chain()["ok"] is False


def test_ancre_hors_site(db, vol):
    i = mk(db, vol)
    for n in range(3):
        put(vol, f"rec/cam1/s{n}.mp4", b"x" * (n + 1) * 100)
        integrity.record("segment", f"rec/cam1/s{n}.mp4")
    anchor = i.head()
    put(vol, "rec/cam1/s9.mp4", b"y" * 50); integrity.record("segment", "rec/cam1/s9.mp4")
    assert i.contains_anchor(anchor) is True and i.contains_anchor({}) is True
    # un attaquant qui possède la clé réécrit toute la chaîne depuis le début : la tête hors site ne correspond plus
    rows = db.query("SELECT id, created_at, kind, path, sha256, size FROM integrity_log ORDER BY id")
    prev = GENESIS
    for r in rows:
        sha = "f" * 64 if r["id"] == rows[1]["id"] else r["sha256"]
        mac = integrity.mac_of(KEY, prev, r["kind"], r["path"], sha, int(r["size"]), r["created_at"])
        db.execute("UPDATE integrity_log SET sha256 = ?, prev_mac = ?, mac = ? WHERE id = ?", (sha, prev, mac, r["id"]))
        prev = mac
    forged = Integrity(db, str(vol), KEY)
    assert forged.verify_chain()["ok"] is True                                                              # chaîne cohérente (il a la clé) …
    assert forged.contains_anchor(anchor) is False                                                          # … mais elle ne contient plus la tête enregistrée hors site


def test_jamais_bloquant_et_inactif_sans_cle(db, vol, tmp_path):
    integrity.install(None)
    integrity.record("segment", "rec/cam1/absent.mp4")                                                      # sans effet, sans erreur
    integrity.note_deleted("rec/cam1/absent.mp4")
    assert db.one("SELECT COUNT(*) AS n FROM integrity_log")["n"] == 0
    i = mk(db, vol)
    integrity.record("segment", "rec/cam1/introuvable.mp4")                                                 # fichier absent : ignoré
    integrity.record("inconnu", "rec/cam1/x")
    put(vol, "rec/cam1/ok.mp4", b"z" * 10)
    db.execute("DROP TABLE integrity_log") if db.kind == "sqlite" else None
    integrity.record("segment", "rec/cam1/ok.mp4")                                                          # base cassée : erreur comptée, jamais propagée
    assert i.stats["errors"] >= 1
    assert load_key(str(tmp_path / "nope")) is None
    k = tmp_path / "k"; k.write_text("zz"); assert load_key(str(k)) is None
    k.write_text("ab" * 32 + "\n"); assert load_key(str(k)) == bytes.fromhex("ab" * 32)


def test_reference_initiale_sur_un_volume_existant(db, vol):
    for n in range(3):
        put(vol, f"rec/cam1/old{n}.mp4", os.urandom(300))
    put(vol, "ev/cam1/20261201T000000Z_1.jpg", b"img"); put(vol, "ev/cam1/20261201T000000Z_1_t.jpg", b"thumb"); put(vol, "ev/cam1/20261201T000000Z_1.mp4", b"clip")
    i = mk(db, vol)
    assert i.baseline() == 5                                                                                # 3 segments + image + clip (la vignette n'est pas inscrite)
    assert i.baseline() == 0                                                                                # idempotent
    assert i.verify_files()["checked"] == 5 and i.verify_chain()["ok"] is True


def test_echantillon_et_limite(db, vol):
    i = mk(db, vol)
    for n in range(40):
        put(vol, f"rec/cam1/s{n}.mp4", os.urandom(64))
        integrity.record("segment", f"rec/cam1/s{n}.mp4")
    r = i.verify_files(sample=0.25, rng=random.Random(1))
    assert 3 <= r["checked"] <= 20 and r["tracked"] == 40
    assert i.verify_files(max_files=7)["checked"] == 7
    only = {"rec/cam1/s3.mp4", "rec/cam1/s4.mp4"}
    assert i.verify_files(only_paths=only)["checked"] == 2


def test_ecritures_simultanees_chaine_unique(db, vol):
    import threading
    i = mk(db, vol)
    def work(t):
        for n in range(25):
            put(vol, f"rec/cam1/t{t}_{n}.mp4", os.urandom(64))
            integrity.record("segment", f"rec/cam1/t{t}_{n}.mp4")
    ths = [threading.Thread(target=work, args=(t,)) for t in range(4)]
    [t.start() for t in ths]; [t.join() for t in ths]
    r = i.verify_chain()
    assert r["ok"] is True and r["rows"] == 100                                                  # aucune bifurcation
