"""Instantanés, exports et images de chronologie : vrais segments MP4 (FFmpeg), vraie base (schéma des migrations Laravel)."""
import os
import subprocess
import time
from datetime import datetime, timedelta, timezone
from pathlib import Path

import pytest

from nvr_core import media
from nvr_core.retention import probe_duration

T0 = datetime(2026, 12, 24, 10, 0, 0, tzinfo=timezone.utc)


def _stamp(t):
    return t.strftime("%Y%m%dT%H%M%SZ")


@pytest.fixture
def vol(db, tmp_path, mysql_ready):
    """Volume avec 4 segments d'une seconde-et-demie chacun, consécutifs sur 6 s pour la caméra 1 (image qui change à chaque segment)."""
    root = tmp_path / "vol"
    (root / "rec" / "cam1").mkdir(parents=True)
    (root / ".nvr-volume").write_text("x")
    segs = []
    for i in range(4):
        start = T0 + timedelta(seconds=i * 6)
        rel = f"rec/cam1/{_stamp(start)}.mp4"
        subprocess.run(["ffmpeg", "-hide_banner", "-loglevel", "error", "-y", "-f", "lavfi", "-i", f"testsrc2=size=640x360:rate=10,hue=h={i * 60}", "-f", "lavfi", "-i", "anullsrc", "-t", "6",
                        "-c:v", "libx264", "-g", "10", "-pix_fmt", "yuv420p", "-an", "-movflags", "+frag_keyframe+empty_moov+default_base_moof", str(root / rel)], check=True)
        db.execute("INSERT INTO segments (camera_id, start_at, end_at, size, path, locked, has_audio) VALUES (1, ?, ?, ?, ?, 0, 0)",
                   (media.to_db(start), media.to_db(start + timedelta(seconds=6)), (root / rel).stat().st_size, rel))
        segs.append(start)
    admin = mysql_ready[1] if mysql_ready else db
    if not admin.one("SELECT id FROM users WHERE id = 1"):
        admin.execute("INSERT INTO users (id, login, name, role, password, created_at, updated_at) VALUES (1, 'u', 'u', 'admin', 'x', ?, ?)", (media.to_db(T0), media.to_db(T0)))
    return root, admin


def test_instantane_a_un_instant_donne(db, vol):
    root, _ = vol
    jpg = media.frame_at(db, str(root), 1, T0 + timedelta(seconds=9.5), require_mount=False)
    assert jpg and jpg[:2] == b"\xff\xd8"
    small = media.frame_at(db, str(root), 1, T0 + timedelta(seconds=9.5), require_mount=False, width=320)
    assert small and len(small) < len(jpg)
    # deux instants de segments différents (teinte différente) donnent deux images différentes
    other = media.frame_at(db, str(root), 1, T0 + timedelta(seconds=19), require_mount=False)
    assert other and other != jpg


def test_instantane_sans_enregistrement_ni_volume(db, vol, tmp_path):
    root, _ = vol
    assert media.frame_at(db, str(root), 1, T0 + timedelta(hours=3), require_mount=False) is None          # trou
    assert media.frame_at(db, str(root), 2, T0 + timedelta(seconds=3), require_mount=False) is None        # autre caméra : rien
    (root / ".nvr-volume").unlink()
    assert media.frame_at(db, str(root), 1, T0 + timedelta(seconds=3), require_mount=False) is None        # volume non initialisé : aucune lecture


def test_image_en_cache_nom_deterministe_et_reutilisee(db, vol):
    root, _ = vol
    at = T0 + timedelta(seconds=7)
    rel = media.cached_frame(db, str(root), 1, at, 320, require_mount=False)
    assert rel == f"ev/tl/cam1/{int(at.timestamp() * 1000)}_320.jpg" and (root / rel).stat().st_size > 0
    m = (root / rel).stat().st_mtime_ns
    assert media.cached_frame(db, str(root), 1, at, 320, require_mount=False) == rel and (root / rel).stat().st_mtime_ns == m   # pas recalculée
    assert media.cached_frame(db, str(root), 1, T0 + timedelta(hours=2), 320, require_mount=False) is None


def test_export_assemble_sans_reencodage_et_purge(db, vol):
    root, admin = vol
    admin.execute("INSERT INTO exports (camera_id, user_id, from_at, to_at, status, expires_at, created_at) VALUES (1, 1, ?, ?, 'pending', ?, ?)",
                  (media.to_db(T0 + timedelta(seconds=4)), media.to_db(T0 + timedelta(seconds=16)), media.to_db(datetime.now(timezone.utc) + timedelta(days=1)), media.to_db(datetime.now(timezone.utc))))
    eid = db.one("SELECT id FROM exports")["id"]
    ex = media.Exporter(db, str(root), False)
    assert ex.start(eid) and not ex.start(eid)                        # un export ne démarre qu'une fois
    for _ in range(100):
        row = db.one("SELECT * FROM exports WHERE id = ?", (eid,))
        if row["status"] in ("done", "failed"):
            break
        time.sleep(0.2)
    assert row["status"] == "done", row
    out = root / row["path"]
    assert row["path"] == f"ev/exports/{eid}.mp4" and row["size"] == out.stat().st_size
    assert 11 <= probe_duration(str(out)) <= 16          # 12 s demandées ; coupe à l'image clé précédente (copie des flux)
    codec = subprocess.run(["ffprobe", "-v", "error", "-select_streams", "v:0", "-show_entries", "stream=codec_name", "-of", "csv=p=0", str(out)], capture_output=True, text=True).stdout.strip()
    assert codec == "h264"
    # expiré → fichier et ligne supprimés ; non expiré → conservé
    assert ex.purge(datetime.now(timezone.utc)) == 0 and out.exists()
    assert ex.purge(datetime.now(timezone.utc) + timedelta(days=2)) == 1 and not out.exists() and db.one("SELECT id FROM exports") is None


@pytest.mark.parametrize("frm,to,why", [(0, 0, "durée nulle"), (0, 3 * 3600, "plus de 30 minutes"), (7200, 7210, "aucun enregistrement")])
def test_export_refuse_les_plages_invalides(db, vol, frm, to, why):
    root, admin = vol
    admin.execute("INSERT INTO exports (camera_id, user_id, from_at, to_at, status, expires_at, created_at) VALUES (1, 1, ?, ?, 'pending', ?, ?)",
                  (media.to_db(T0 + timedelta(seconds=frm)), media.to_db(T0 + timedelta(seconds=to)), media.to_db(datetime.now(timezone.utc) + timedelta(days=1)), media.to_db(datetime.now(timezone.utc))))
    eid = db.one("SELECT id FROM exports")["id"]
    media.Exporter(db, str(root), False).start(eid)
    for _ in range(50):
        row = db.one("SELECT status, error FROM exports WHERE id = ?", (eid,))
        if row["status"] != "running":
            break
        time.sleep(0.1)
    assert row["status"] == "failed" and row["error"], why
    assert not list((root / "ev" / "exports").glob("*.mp4")) if (root / "ev" / "exports").exists() else True


def test_export_sans_volume_ne_cree_rien(db, vol):
    root, admin = vol
    (root / ".nvr-volume").unlink()
    admin.execute("INSERT INTO exports (camera_id, user_id, from_at, to_at, status, expires_at, created_at) VALUES (1, 1, ?, ?, 'pending', ?, ?)",
                  (media.to_db(T0), media.to_db(T0 + timedelta(seconds=10)), media.to_db(datetime.now(timezone.utc) + timedelta(days=1)), media.to_db(datetime.now(timezone.utc))))
    eid = db.one("SELECT id FROM exports")["id"]
    media.Exporter(db, str(root), True).start(eid)
    time.sleep(1)
    assert db.one("SELECT status FROM exports WHERE id = ?", (eid,))["status"] == "failed" and not (root / "ev").exists()


def test_purge_du_cache_ne_supprime_que_les_images_de_plus_d_une_heure(db, vol):
    root, _ = vol
    fresh = media.cached_frame(db, str(root), 1, T0 + timedelta(seconds=7), 320, require_mount=False)
    old = media.cached_frame(db, str(root), 1, T0 + timedelta(seconds=13), 160, require_mount=False)
    os.utime(root / old, (time.time() - 7200, time.time() - 7200))
    media.Exporter(db, str(root), False).purge(datetime.now(timezone.utc))
    assert (root / fresh).exists() and not (root / old).exists()
