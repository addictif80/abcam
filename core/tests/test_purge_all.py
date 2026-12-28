"""Purge totale des enregistrements locaux (action explicite d'un super-administrateur)."""
import os
import time
from datetime import datetime, timedelta, timezone
from pathlib import Path

import pytest

from nvr_core import integrity as integ
from nvr_core import retention
from nvr_core.db import to_db

NOW = datetime(2026, 12, 28, 12, 0, 0, tzinfo=timezone.utc)


def wait(fn, t=15, step=0.1):
    end = time.time() + t
    while time.time() < end:
        v = fn()
        if v:
            return v
        time.sleep(step)
    return None


@pytest.fixture
def vol(db, tmp_path):
    root = tmp_path / "nvr"
    for d in ("rec/cam1", "ev/cam1"):
        (root / d).mkdir(parents=True)
    (root / ".nvr-volume").write_text("x")

    def seg(name, age_s, locked=0):
        p = f"rec/cam1/{name}.mp4"
        (root / p).write_bytes(os.urandom(2000))
        start = NOW - timedelta(seconds=age_s + 60)
        db.execute("INSERT INTO segments (camera_id, start_at, end_at, path, size, has_audio, locked) VALUES (1,?,?,?,2000,0,?)", (to_db(start), to_db(start + timedelta(seconds=60)), p, locked))
        return p

    def ev(n, age_s, locked=0):
        files = {k: f"ev/cam1/{n}{suf}" for k, suf in (("image_path", ".jpg"), ("thumb_path", "_t.jpg"), ("clip_path", ".mp4"), ("bbox_image_path", "_b.jpg"))}
        for f in files.values():
            (root / f).write_bytes(os.urandom(500))
        db.execute("INSERT INTO events (camera_id, started_at, type, source, locked, image_path, thumb_path, clip_path, bbox_image_path) VALUES (1,?, 'person','motion',?,?,?,?,?)",
                   (to_db(NOW - timedelta(seconds=age_s)), locked, files["image_path"], files["thumb_path"], files["clip_path"], files["bbox_image_path"]))
        return files
    return type("V", (), {"root": root, "seg": staticmethod(seg), "ev": staticmethod(ev), "db": db})


def count(db, table, where=""):
    return db.one(f"SELECT COUNT(*) AS n FROM {table} {where}")["n"]


def test_tout_est_supprime_sauf_verrouille_et_segment_en_cours(vol):
    old = [vol.seg(f"20261201T0{i}0000Z", 86400 * 3 + i * 100) for i in range(4)]
    locked = vol.seg("20261202T000000Z", 86400 * 2, locked=1)
    live = vol.seg("20261228T115900Z", 20)                                    # segment tout juste terminé : peut être encore ouvert par FFmpeg
    e_old = vol.ev("20261201T010000Z_1", 86400 * 3)
    e_lock = vol.ev("20261201T020000Z_2", 86400 * 3, locked=1)
    e_new = vol.ev("20261228T115950Z_3", 10)
    r = retention.purge_all(vol.db, str(vol.root), NOW, include_locked=False, require_mount=False)
    assert r["segments"] == 4 and r["events"] == 1 and r["failed"] == 0 and r["bytes"] == 8000 and r["kept_recent"] == 1
    assert not any((vol.root / p).exists() for p in old) and all(not (vol.root / f).exists() for f in e_old.values())
    assert (vol.root / locked).exists() and (vol.root / live).exists() and all((vol.root / f).exists() for f in e_lock.values()) and all((vol.root / f).exists() for f in e_new.values())
    assert count(vol.db, "segments") == 2 and count(vol.db, "events") == 2
    assert count(vol.db, "segments", "WHERE locked = 1") == 1 and count(vol.db, "events", "WHERE locked = 1") == 1


def test_option_inclure_les_verrouilles(vol):
    locked = vol.seg("20261202T000000Z", 86400 * 2, locked=1)
    e_lock = vol.ev("20261201T020000Z_2", 86400 * 3, locked=1)
    r = retention.purge_all(vol.db, str(vol.root), NOW, include_locked=True, require_mount=False)
    assert r["segments"] == 1 and r["events"] == 1 and not (vol.root / locked).exists() and all(not (vol.root / f).exists() for f in e_lock.values())
    assert count(vol.db, "segments") == 0 and count(vol.db, "events") == 0


def test_volume_absent_rien_n_est_supprime(vol):
    p = vol.seg("20261201T000000Z", 86400 * 3)
    (vol.root / ".nvr-volume").unlink()
    r = retention.purge_all(vol.db, str(vol.root), NOW, require_mount=False)
    assert r["skipped"] == "volume absent" and (vol.root / p).exists() and count(vol.db, "segments") == 1


def test_une_suppression_impossible_n_arrete_pas_la_purge_et_est_comptee(vol, monkeypatch):
    a = vol.seg("20261201T000000Z", 86400 * 3); b = vol.seg("20261201T010000Z", 86400 * 3 - 500); c = vol.seg("20261201T020000Z", 86400 * 3 - 900)
    real = retention._unlink
    monkeypatch.setattr(retention, "_unlink", lambda root, rel: False if rel == b else real(root, rel))
    r = retention.purge_all(vol.db, str(vol.root), NOW, require_mount=False)
    assert r["segments"] == 2 and r["failed"] == 1 and (vol.root / b).exists() and count(vol.db, "segments") == 1            # pas de boucle infinie sur l'échec


def test_la_suppression_est_inscrite_au_journal_d_integrite(vol, db):
    i = integ.Integrity(db, str(vol.root), bytes.fromhex("33" * 32))
    integ.install(i)
    try:
        p = vol.seg("20261201T000000Z", 86400 * 3)
        integ.record("segment", p)
        retention.purge_all(db, str(vol.root), NOW, require_mount=False)
        assert i.verify_chain()["ok"] and i.verify_files()["missing"] == []                                                    # suppression LÉGITIME : aucune alerte « disparu sans trace »
    finally:
        integ.install(None)


def test_chemins_hors_volume_jamais_supprimes(vol, tmp_path):
    outside = tmp_path / "hors.mp4"; outside.write_bytes(b"x")
    vol.db.execute("INSERT INTO segments (camera_id, start_at, end_at, path, size, has_audio, locked) VALUES (1,?,?,?,1,0,0)", (to_db(NOW - timedelta(days=3)), to_db(NOW - timedelta(days=3) + timedelta(seconds=60)), "../hors.mp4"))
    r = retention.purge_all(vol.db, str(vol.root), NOW, require_mount=False)
    assert outside.exists() and r["failed"] == 1


def test_api_purge_en_tache_de_fond(db, tmp_path, monkeypatch):
    import json
    from nvr_core.api import Config, Service
    rt = tmp_path / "runtime.json"; rt.write_text(json.dumps({"scan_subnets": ["192.168.1.0/24"]}))
    root = tmp_path / "vol"; (root / "rec/cam1").mkdir(parents=True); (root / ".nvr-volume").write_text("x")
    monkeypatch.setenv("NVR_RUNTIME_JSON", str(rt)); monkeypatch.setenv("NVR_STORAGE_ROOT", str(root)); monkeypatch.setenv("NVR_REQUIRE_MOUNT", "0")
    s = Service(Config(), db=db)
    old = datetime.now(timezone.utc) - timedelta(days=3)
    for i in range(3):
        p = f"rec/cam1/s{i}.mp4"; (root / p).write_bytes(b"x" * 100)
        db.execute("INSERT INTO segments (camera_id, start_at, end_at, path, size, has_audio, locked) VALUES (1,?,?,?,100,0,?)", (to_db(old + timedelta(minutes=i)), to_db(old + timedelta(minutes=i, seconds=60)), p, 1 if i == 0 else 0))
    assert s.dispatch("GET", "/purge/status", {})[1]["state"] == "idle"
    assert s.dispatch("POST", "/purge/all", {})[0] == 202
    assert wait(lambda: s.dispatch("GET", "/purge/status", {})[1]["state"] == "done")
    st = s.dispatch("GET", "/purge/status", {})[1]
    assert st["segments"] == 2 and st["failed"] == 0 and st["include_locked"] is False and count(db, "segments") == 1
    assert s.dispatch("POST", "/purge/all", {"include_locked": "true"})[0] == 202                    # « true » texte ≠ vrai booléen : les verrouillés restent protégés
    assert wait(lambda: s.dispatch("GET", "/purge/status", {})[1]["state"] == "done" and s.dispatch("GET", "/purge/status", {})[1]["include_locked"] is False)
    assert count(db, "segments") == 1
    assert s.dispatch("POST", "/purge/all", {"include_locked": True})[0] == 202
    assert wait(lambda: count(db, "segments") == 0)
