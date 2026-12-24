import os
import shutil
import signal
import subprocess
import time
from datetime import datetime, timedelta, timezone
from pathlib import Path

import pytest

from nvr_core import retention
from nvr_core.db import to_db
from nvr_core.recorder import RecCfg, RecorderManager, build_cmd, parse_cfg, parse_name

NOW = datetime(2026, 12, 24, 12, 0, 0, tzinfo=timezone.utc)


@pytest.fixture
def vol(tmp_path):
    root = tmp_path / "nvr"
    (root / "rec" / "cam1").mkdir(parents=True)
    (root / ".nvr-volume").write_text("x")
    return root


def mgr(db, vol, **kw):
    return RecorderManager(db, str(vol), rtsp_port=18756, segment_s=kw.pop("segment_s", 3), require_mount=False, **kw)


def add_seg(db, vol, cam, when, locked=False, size=10, make_file=True):
    name = when.strftime("%Y%m%dT%H%M%SZ.mp4")
    rel = f"rec/cam{cam}/{name}"
    if make_file:
        (vol / "rec" / f"cam{cam}").mkdir(parents=True, exist_ok=True)
        (vol / rel).write_bytes(b"x" * size)
    db.execute("INSERT INTO segments (camera_id, start_at, end_at, path, size, locked) VALUES (?,?,?,?,?,?)",
               (cam, to_db(when), to_db(when + timedelta(seconds=60)), rel, size, 1 if locked else 0))
    return rel


# --- commande FFmpeg et noms ------------------------------------------------------------------------------------------
def test_commande_sans_reencodage_sans_audio_sans_secret():
    c = build_cmd("/usr/bin/ffmpeg", 8554, 3, "/mnt/nvr", False, 60)
    assert c[c.index("-c:v") + 1] == "copy" and "-an" in c and "aac" not in c
    assert "rtsp://127.0.0.1:8554/cam3_main" in c and c[-1] == "/mnt/nvr/rec/cam3/%Y%m%dT%H%M%SZ.mp4"
    assert c[c.index("-segment_time") + 1] == "60" and "-segment_atclocktime" in c
    assert not any("@" in x or "password" in x.lower() for x in c)          # aucun identifiant caméra : source locale go2rtc


def test_audio_actif_pcm_vers_aac():
    c = build_cmd("ffmpeg", 8554, 1, "/mnt/nvr", True, 60)
    assert "-an" not in c and c[c.index("-c:a") + 1] == "aac"


def test_noms_de_segments():
    assert parse_name("20261224T150004Z.mp4") == datetime(2026, 12, 24, 15, 0, 4, tzinfo=timezone.utc)
    assert parse_name("../../etc/passwd") is None and parse_name("20261224T150004Z.mp4.tmp") is None


def test_config_invalide_tolere():
    assert parse_cfg(None).mode == "off" and parse_cfg({"mode": "x"}).mode == "off" and parse_cfg({"mode": "continuous", "pre_s": 999}).pre_s == 60


# --- indexation --------------------------------------------------------------------------------------------------------
def test_segment_ferme_inscrit_une_seule_fois(db, vol):
    m = mgr(db, vol)
    (vol / "rec/cam1/20261224T120000Z.mp4").write_bytes(b"x" * 100)
    m.on_segment(1, "20261224T120000Z.mp4", 60.0)
    m.on_segment(1, "20261224T120000Z.mp4", 60.0)
    rows = db.query("SELECT * FROM segments")
    assert len(rows) == 1 and rows[0]["size"] == 100 and rows[0]["path"] == "rec/cam1/20261224T120000Z.mp4" and str(rows[0]["end_at"]).startswith("2026-12-24 12:01:00")


def test_segment_vide_absent_ou_volume_absent_ignore(db, vol):
    m = mgr(db, vol)
    (vol / "rec/cam1/20261224T120000Z.mp4").write_bytes(b"")
    m.on_segment(1, "20261224T120000Z.mp4", 60); m.on_segment(1, "20261224T120100Z.mp4", 60); m.on_segment(1, "../evil.mp4", 60)
    (vol / "rec/cam1/20261224T120200Z.mp4").write_bytes(b"x")
    (vol / ".nvr-volume").unlink()
    m.on_segment(1, "20261224T120200Z.mp4", 60)
    assert db.query("SELECT * FROM segments") == []


# --- purge, verrouillage, volume --------------------------------------------------------------------------------------
def test_purge_respecte_retention_et_verrous(db, vol):
    old, recent = NOW - timedelta(days=8), NOW - timedelta(days=2)
    a = add_seg(db, vol, 1, old)
    b = add_seg(db, vol, 1, old + timedelta(minutes=1), locked=True)
    c = add_seg(db, vol, 1, recent)
    r = retention.purge_expired(db, str(vol), NOW, 7, require_mount=False)
    assert r["segments"] == 1 and not (vol / a).exists() and (vol / b).exists() and (vol / c).exists()
    assert {x["path"] for x in db.query("SELECT path FROM segments")} == {b, c}


def test_rien_n_est_purge_si_le_volume_n_est_pas_pret(db, vol):
    a = add_seg(db, vol, 1, NOW - timedelta(days=30))
    (vol / ".nvr-volume").unlink()
    assert retention.purge_expired(db, str(vol), NOW, 7, require_mount=False) == {"skipped": "volume absent"}
    assert retention.reconcile(db, str(vol), NOW, require_mount=False) == {"skipped": "volume absent"}
    assert retention.free_up(db, str(vol), 10**15, require_mount=False) == 0
    assert (vol / a).exists() and db.one("SELECT COUNT(*) AS n FROM segments")["n"] == 1


def test_purge_ne_sort_jamais_du_volume(db, vol, tmp_path):
    victim = tmp_path / "hors-volume.txt"
    victim.write_text("précieux")
    db.execute("INSERT INTO segments (camera_id, start_at, end_at, path, size, locked) VALUES (1, ?, ?, ?, 1, 0)", (to_db(NOW - timedelta(days=30)), to_db(NOW), "../hors-volume.txt"))
    retention.purge_expired(db, str(vol), NOW, 7, require_mount=False)
    assert victim.read_text() == "précieux"


def test_purge_des_evenements_et_de_leurs_images(db, vol):
    (vol / "ev").mkdir()
    (vol / "ev/a.jpg").write_bytes(b"j"); (vol / "ev/b.jpg").write_bytes(b"j")
    for name, locked in (("a", 0), ("b", 1)):
        db.execute("INSERT INTO events (camera_id, started_at, type, source, image_path, locked) VALUES (1, ?, 'motion', 'motion', ?, ?)", (to_db(NOW - timedelta(days=9)), f"ev/{name}.jpg", locked))
    r = retention.purge_expired(db, str(vol), NOW, 7, require_mount=False)
    assert r["events"] == 1 and not (vol / "ev/a.jpg").exists() and (vol / "ev/b.jpg").exists()


def test_liberer_de_la_place_supprime_les_plus_anciens_non_verrouilles(db, vol, monkeypatch):
    p1 = add_seg(db, vol, 1, NOW - timedelta(hours=3))
    p2 = add_seg(db, vol, 1, NOW - timedelta(hours=2), locked=True)
    p3 = add_seg(db, vol, 1, NOW - timedelta(hours=1))
    free = {"v": 0}
    monkeypatch.setattr(shutil, "disk_usage", lambda p: type("U", (), {"free": free["v"], "total": 100})())
    orig = retention._unlink
    monkeypatch.setattr(retention, "_unlink", lambda r, rel: (free.__setitem__("v", free["v"] + 50), orig(r, rel))[1])
    n = retention.free_up(db, str(vol), 100, require_mount=False)
    assert n == 2 and not (vol / p1).exists() and (vol / p2).exists() and not (vol / p3).exists()


# --- réconciliation -----------------------------------------------------------------------------------------------------
def test_reconciliation_disque_base(db, vol):
    gone = add_seg(db, vol, 1, NOW - timedelta(hours=5), make_file=False)
    locked_gone = add_seg(db, vol, 1, NOW - timedelta(hours=4), locked=True, make_file=False)
    ok = add_seg(db, vol, 1, NOW - timedelta(hours=3))
    orphan = vol / "rec/cam1/20261224T073000Z.mp4"
    orphan.write_bytes(b"x" * 50); os.utime(orphan, (NOW.timestamp() - 3600,) * 2)
    fresh = vol / "rec/cam1/20261224T115900Z.mp4"
    fresh.write_bytes(b"x" * 50); os.utime(fresh, (NOW.timestamp() - 10,) * 2)
    empty = vol / "rec/cam1/20261224T060000Z.mp4"
    empty.write_bytes(b""); os.utime(empty, (NOW.timestamp() - 3600,) * 2)
    (vol / "rec/cam1/notes.txt").write_text("à ne pas toucher")
    r = retention.reconcile(db, str(vol), NOW, require_mount=False, probe=lambda p: 42.0)
    assert r == {"rows_removed": 1, "indexed": 1, "bad_files": 1, "locked_missing": 1}
    paths = {x["path"] for x in db.query("SELECT path FROM segments")}
    assert gone not in paths and locked_gone in paths and ok in paths and "rec/cam1/20261224T073000Z.mp4" in paths   # verrouillé jamais effacé en silence
    assert fresh.exists() and (vol / "rec/cam1/notes.txt").exists() and not empty.exists()                            # fichier récent (en cours d'écriture) laissé
    row = db.one("SELECT * FROM segments WHERE path = 'rec/cam1/20261224T073000Z.mp4'")
    assert str(row["start_at"]).startswith("2026-12-24 07:30:00") and str(row["end_at"]).startswith("2026-12-24 07:30:42")


# --- enregistrement réel (FFmpeg + go2rtc + fausse caméra H.264) ---------------------------------------------------------
def wait(fn, t=30):
    end = time.time() + t
    while time.time() < end:
        v = fn()
        if v:
            return v
        time.sleep(0.4)
    return None


def n_segments(db, cam=1):
    return db.one("SELECT COUNT(*) AS n FROM segments WHERE camera_id = ?", (cam,))["n"]


def ffmpeg_pids():
    out = subprocess.run(["pgrep", "-f", "rtsp://127.0.0.1:18756/cam1_main"], capture_output=True, text=True).stdout.split()
    return [int(x) for x in out]


def test_enregistrement_continu_supervise(db, vol, stream_stack):
    m = mgr(db, vol, stall_s=6)
    try:
        m.apply({1: RecCfg("continuous")})
        assert wait(lambda: n_segments(db) >= 3, 40), "pas de segments indexés"
        rows = db.query("SELECT * FROM segments WHERE camera_id = 1 ORDER BY start_at")
        for r in rows:
            f = vol / r["path"]
            assert f.is_file() and r["size"] == f.stat().st_size > 10000
            p = subprocess.run(["ffprobe", "-v", "error", "-show_entries", "stream=codec_name,width", "-of", "csv=p=0", str(f)], capture_output=True, text=True)
            assert "h264" in p.stdout and "1280" in p.stdout                      # vidéo non réencodée, lisible
        gaps = [(__import__("nvr_core.db", fromlist=["from_db"]).from_db(b["start_at"]) - __import__("nvr_core.db", fromlist=["from_db"]).from_db(a["end_at"])).total_seconds() for a, b in zip(rows, rows[1:])]
        assert all(abs(g) < 1.5 for g in gaps), gaps                                # segments contigus
        assert m.status()["cameras"][1]["state"] == "recording"

        # 1. FFmpeg tué brutalement : relance automatique, l'enregistrement reprend
        n0 = n_segments(db)
        for pid in ffmpeg_pids():
            os.kill(pid, signal.SIGKILL)
        assert wait(lambda: m.status()["cameras"][1]["restarts"] >= 1, 15)
        assert wait(lambda: n_segments(db) > n0 + 0 and ffmpeg_pids(), 40), "enregistrement non repris"

        # 2. Flux figé (processus vivant mais plus d'écriture) : détecté, relancé
        r0 = m.status()["cameras"][1]["restarts"]
        for pid in ffmpeg_pids():
            os.kill(pid, signal.SIGSTOP)
        assert wait(lambda: m.status()["cameras"][1]["restarts"] > r0, 40), "flux figé non détecté"
        assert "figé" in (m.status()["cameras"][1]["error"] or "")
        assert wait(lambda: ffmpeg_pids(), 15)

        # 3. Volume démonté : plus aucun FFmpeg, plus aucune écriture ; remonté : reprise
        (vol / ".nvr-volume").unlink()
        assert wait(lambda: not ffmpeg_pids(), 20), "FFmpeg encore actif sans volume"
        files = sorted((vol / "rec/cam1").glob("*.mp4")); time.sleep(4)
        assert sorted((vol / "rec/cam1").glob("*.mp4")) == files
        assert m.status()["cameras"][1]["state"] == "volume_absent"
        (vol / ".nvr-volume").write_text("x")
        assert wait(lambda: ffmpeg_pids(), 20), "reprise après remontage"

        # 4. Mode « off » : arrêt propre
        m.apply({1: RecCfg("off")})
        assert wait(lambda: not ffmpeg_pids(), 15)
    finally:
        m.shutdown()
        for pid in ffmpeg_pids():
            os.kill(pid, signal.SIGKILL)


def test_disque_plein_arrete_les_ecritures_sans_toucher_aux_verrouilles(db, vol, stream_stack, monkeypatch):
    locked = add_seg(db, vol, 1, NOW - timedelta(days=30), locked=True)
    m = mgr(db, vol, stall_s=6)
    real = shutil.disk_usage
    monkeypatch.setattr(shutil, "disk_usage", lambda p: type("U", (), {"free": 0, "total": 10**12})())
    try:
        m.tick()
        assert m.disk_full is True
        m.apply({1: RecCfg("continuous")})
        time.sleep(6)
        assert not ffmpeg_pids() and m.status()["cameras"][1]["state"] == "disk_full" and (vol / locked).exists()
        monkeypatch.setattr(shutil, "disk_usage", real)
        m.tick()
        assert m.disk_full is False and wait(lambda: ffmpeg_pids(), 20)
    finally:
        m.shutdown()
        for pid in ffmpeg_pids():
            os.kill(pid, signal.SIGKILL)


def test_chevauchement_rogne_au_segment_suivant(db, vol):
    m = mgr(db, vol)
    for name, dur in (("20261224T120000Z.mp4", 5.0), ("20261224T120003Z.mp4", 3.0)):      # 1er segment : 5 s de contenu pour 3 s réelles
        (vol / "rec/cam1" / name).write_bytes(b"x" * 100)
        m.on_segment(1, name, dur)
    a, b = db.query("SELECT start_at, end_at FROM segments ORDER BY start_at")
    assert str(a["end_at"]).startswith("2026-12-24 12:00:03") and str(b["start_at"]).startswith("2026-12-24 12:00:03") and str(b["end_at"]).startswith("2026-12-24 12:00:06")
    (vol / "rec/cam2").mkdir()
    (vol / "rec/cam2/20261224T120001Z.mp4").write_bytes(b"x")
    m.on_segment(2, "20261224T120001Z.mp4", 3.0)                                            # une autre caméra n'est jamais touchée
    assert str(db.one("SELECT end_at FROM segments WHERE camera_id = 1 ORDER BY start_at LIMIT 1")["end_at"]).startswith("2026-12-24 12:00:03")


def test_reglage_de_retention_lu_en_base(db, vol):
    assert mgr(db, vol).retention_days() == 7                       # défaut sans réglage
    if db.kind == "mysql":
        pytest.skip("écriture de réglage réservée à Laravel (droit SELECT seulement pour nvr-core)")
    db.execute('INSERT INTO settings ("key", value, is_secret) VALUES (\'retention_days\', \'14\', 0)')
    assert mgr(db, vol).retention_days() == 14


def test_droits_minimaux_du_compte_nvr_core(db):
    """Sur un vrai MariaDB, le compte du service ne peut lire ni écrire hors de son périmètre."""
    if db.kind != "mysql":
        pytest.skip("MariaDB requis (NVR_TEST_MYSQL)")
    import pymysql
    for sql in ("SELECT * FROM users", "UPDATE cameras SET name = 'x'", "DELETE FROM cameras", "INSERT INTO settings (`key`, value) VALUES ('a','b')", "DROP TABLE segments", "SELECT * FROM audit_log"):
        with pytest.raises(pymysql.err.OperationalError):
            db.query(sql)
    assert db.query("SELECT id FROM cameras") and db.query("SELECT * FROM segments") == [] and db.query("SELECT * FROM events") == []
