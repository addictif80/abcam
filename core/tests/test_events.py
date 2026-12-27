import json
import os
import signal
import subprocess
import threading
import time
from datetime import timezone
from pathlib import Path

import pytest

from nvr_core.db import from_db
from nvr_core.detector import MotionManager
from nvr_core.events import EventManager
from nvr_core.g2api import Go2rtc
from nvr_core.motion import DetectCfg
from nvr_core.recorder import RecCfg, RecorderManager
from nvr_core.ring import Ring


def wait(fn, t=60, step=0.5):
    end = time.time() + t
    while time.time() < end:
        v = fn()
        if v:
            return v
        time.sleep(step)
    return None


def probe(path):
    out = subprocess.run(["ffprobe", "-v", "error", "-show_entries", "format=duration:stream=codec_name,width", "-of", "json", str(path)], capture_output=True, text=True)
    j = json.loads(out.stdout or "{}")
    return float(j["format"].get("duration") or 0), j["streams"][0]["codec_name"], j["streams"][0]["width"]


def pids(port):
    return [int(x) for x in subprocess.run(["pgrep", "-f", f"rtsp://127.0.0.1:{port}/cam1"], capture_output=True, text=True).stdout.split()]


def build(db, tmp_path, stack, continuous):
    root = tmp_path / "nvr"
    (root / "rec").mkdir(parents=True)
    (root / ".nvr-volume").write_text("x")
    g2 = Go2rtc(stack["sock"])
    ring = Ring(str(tmp_path / "ring"), stack["rtsp_port"], keep_s=120)
    ev = EventManager(db, str(root), False, lambda cam: g2.frame_jpeg(f"cam{cam}_main", 12), ring, segment_s=3)
    ev.configure(1, DetectCfg(enabled=True, sensitivity=6, quiet_s=4), pre_s=5, post_s=6)
    last_ptz = {}
    motion = MotionManager(ev, stack["rtsp_port"], last_ptz)
    rec = RecorderManager(db, str(root), stack["rtsp_port"], segment_s=3, require_mount=False, stall_s=8)
    if continuous:
        db.execute("UPDATE cameras SET record_mode = 'continuous' WHERE id = 1") if db.kind == "sqlite" else None
        rec.apply({1: RecCfg("continuous")})
    else:
        ring.apply({1})
    motion.apply({1: DetectCfg(enabled=True, sensitivity=6, quiet_s=4)})
    return root, ev, motion, rec, ring


def dump(db, motion, rec, ring):
    return json.dumps({"events": [{k: (str(v)[:40] if v is not None else None) for k, v in r.items() if k in ('id', 'started_at', 'ended_at', 'image_path', 'clip_path', 'bbox')} for r in db.query('SELECT * FROM events')],
                       "motion": motion.status(), "rec": rec.status(), "segments": db.one('SELECT COUNT(*) AS n FROM segments')['n'], "ring": sorted(p.name for p in Path(ring.base).glob('cam1/*'))[-3:]}, default=str)


def stop_all(motion, rec, ring):
    motion.shutdown(); rec.shutdown(); ring.shutdown()
    for port in (18758,):
        for p in pids(port):
            try:
                os.kill(p, signal.SIGKILL)
            except ProcessLookupError:
                pass


def check_event(db, root, ev_id, pre, post):
    e = db.one("SELECT * FROM events WHERE id = ?", (ev_id,))
    assert e["type"] == "motion" and e["source"] == "motion" and 30 <= e["confidence"] <= 95
    img, thumb = root / e["image_path"], root / e["thumb_path"]
    assert img.is_file() and img.read_bytes()[:2] == b"\xff\xd8", "image de l'événement absente"
    assert thumb.is_file() and probe(thumb)[2] == 320, "vignette 320 px absente"
    assert probe(img)[2] == 1280                                           # image PLEINE résolution (flux principal)
    start, end = from_db(e["started_at"]), from_db(e["ended_at"])
    return e, start, end


def test_evenement_complet_avec_enregistrement_continu(db, tmp_path, motion_stack):
    root, ev, motion, rec, ring = build(db, tmp_path, motion_stack, continuous=True)
    try:
        assert wait(lambda: db.one("SELECT id FROM events WHERE ended_at IS NOT NULL AND clip_path IS NOT NULL"), 90), "aucun événement complet : " + dump(db, motion, rec, ring)
        e = db.one("SELECT * FROM events WHERE ended_at IS NOT NULL AND clip_path IS NOT NULL ORDER BY id LIMIT 1")
        e, start, end = check_event(db, root, e["id"], 5, 6)
        assert 2 <= (end - start).total_seconds() <= 20, (start, end)
        clip = root / e["clip_path"]
        dur, codec, width = probe(clip)
        expect = (end - start).total_seconds() + 5 + 6
        assert codec == "h264" and width == 1280                           # non réencodé
        assert expect - 4.5 <= dur <= expect + 4.5, f"clip {dur:.1f} s, attendu ≈ {expect:.1f} s (événement + 5 s avant + 6 s après)"
        bbox = json.loads(e["bbox"]) if e["bbox"] else None
        assert bbox and 0.3 < bbox[1] < 0.65 and bbox[2] < 0.3, bbox         # cadre fiable : le carré blanc, au milieu de la hauteur
    finally:
        stop_all(motion, rec, ring)


def test_evenement_sans_enregistrement_continu_clip_depuis_le_tampon_glissant(db, tmp_path, motion_stack):
    root, ev, motion, rec, ring = build(db, tmp_path, motion_stack, continuous=False)
    try:
        assert wait(lambda: db.one("SELECT id FROM events WHERE ended_at IS NOT NULL AND clip_path IS NOT NULL"), 90), "aucun clip issu du tampon"
        e = db.one("SELECT * FROM events WHERE ended_at IS NOT NULL AND clip_path IS NOT NULL ORDER BY id LIMIT 1")
        e, start, end = check_event(db, root, e["id"], 5, 6)
        dur, codec, width = probe(root / e["clip_path"])
        expect = (end - start).total_seconds() + 5 + 6
        assert codec == "h264" and expect - 6 <= dur <= expect + 4, f"clip {dur:.1f} s, attendu ≈ {expect:.1f} s"
        assert db.one("SELECT COUNT(*) AS n FROM segments")["n"] == 0        # rien n'est enregistré durablement hors événement
    finally:
        stop_all(motion, rec, ring)


def test_pas_d_evenement_pendant_un_mouvement_ptz(db, tmp_path, motion_stack):
    root, ev, motion, rec, ring = build(db, tmp_path, motion_stack, continuous=False)
    try:
        t_end = time.time() + 45
        while time.time() < t_end:                                          # la caméra « bouge » en permanence : détection suspendue
            motion.last_ptz[1] = time.time()
            time.sleep(0.5)
        assert db.one("SELECT COUNT(*) AS n FROM events")["n"] == 0
        assert wait(lambda: db.one("SELECT id FROM events"), 60), "la détection ne reprend pas après le mouvement PTZ"
    finally:
        stop_all(motion, rec, ring)


def test_volume_absent_evenement_enregistre_sans_fichier(db, tmp_path, motion_stack):
    root, ev, motion, rec, ring = build(db, tmp_path, motion_stack, continuous=False)
    (root / ".nvr-volume").unlink()
    try:
        assert wait(lambda: db.one("SELECT id FROM events WHERE ended_at IS NOT NULL"), 90)
        time.sleep(3)
        e = db.one("SELECT * FROM events ORDER BY id LIMIT 1")
        assert e["image_path"] is None and e["clip_path"] is None             # rien n'est écrit sur le disque sans volume prêt
        assert not (root / "ev").exists()
    finally:
        stop_all(motion, rec, ring)


def test_image_de_secours_extraite_du_clip_quand_go2rtc_ne_donne_rien(db, tmp_path, motion_stack):
    """La capture à la détection échoue (go2rtc muet) : l'événement doit quand même avoir image + vignette, extraites du clip."""
    root, ev, motion, rec, ring = build(db, tmp_path, motion_stack, continuous=True)
    ev.grab = lambda cam: None
    try:
        assert wait(lambda: db.one("SELECT id FROM events WHERE ended_at IS NOT NULL AND clip_path IS NOT NULL AND image_path IS NOT NULL"), 100), \
            "pas d'image de secours : " + dump(db, motion, rec, ring) + json.dumps({**ev.stats, "err": ev.last_error})
        e = db.one("SELECT * FROM events WHERE image_path IS NOT NULL ORDER BY id LIMIT 1")
        assert ev.stats["image_failures"] >= 1 and ev.stats["images_from_clip"] >= 1 and "secours" in (ev.last_error or "")
        img, thumb = root / e["image_path"], root / e["thumb_path"]
        assert img.read_bytes()[:2] == b"\xff\xd8" and probe(img)[2] == 1280 and probe(thumb)[2] == 320
    finally:
        stop_all(motion, rec, ring)


def test_dossier_ev_non_inscriptible_erreur_explicite(db, tmp_path, monkeypatch):
    """Cas réel de l'installation : /mnt/nvr appartient à root, nvr-core ne peut pas créer « ev ». L'erreur doit être claire, pas silencieuse."""
    root = tmp_path / "nvr"
    (root / "rec").mkdir(parents=True)
    (root / ".nvr-volume").write_text("x")
    ev = EventManager(db, str(root), False, lambda cam: b"\xff\xd8\xff", None, segment_s=3)
    real = Path.mkdir

    def deny(self, *a, **k):
        if "/ev" in str(self):
            raise PermissionError(13, "Permission denied")
        return real(self, *a, **k)
    monkeypatch.setattr(Path, "mkdir", deny)
    ev.configure(1, DetectCfg(enabled=True), 5, 15)
    eid = ev.start(1, time.time(), 0.05, None)
    assert wait(lambda: ev.last_error, 10)
    assert "relancez install.sh" in ev.last_error and "Permission denied" in ev.last_error and "ev/cam1" in ev.last_error
    assert db.one("SELECT image_path FROM events WHERE id = ?", (eid,))["image_path"] is None           # l'événement existe quand même


def test_mode_sur_evenement_segments_reels_autour_de_l_evenement_seulement(db, tmp_path, motion_stack):
    """Vrai FFmpeg / go2rtc : rien sur le disque avant l'événement ; ensuite de vrais segments (avant + événement + après), lisibles, contigus, et un clip."""
    from nvr_core.eventrec import EventRecorder
    root, ev, motion, rec, ring = build(db, tmp_path, motion_stack, continuous=False)
    er = EventRecorder(db, str(root), False, ring, lambda cam: "event")
    ev.recorder, ev.mode_of = er, (lambda cam: "event")
    stop = threading.Event()

    def loop():
        while not stop.wait(1):
            er.step()
    threading.Thread(target=loop, daemon=True).start()
    try:
        time.sleep(3)
        assert db.one("SELECT COUNT(*) AS n FROM segments")["n"] == 0 and not list((root / "rec").glob("cam1/*")), "du disque est écrit alors qu'il ne se passe rien"
        assert wait(lambda: db.one("SELECT id FROM events WHERE ended_at IS NOT NULL AND clip_path IS NOT NULL"), 100), "aucun événement complet : " + dump(db, motion, rec, ring)
        e = db.one("SELECT * FROM events WHERE ended_at IS NOT NULL AND clip_path IS NOT NULL ORDER BY id LIMIT 1")
        start, end = from_db(e["started_at"]), from_db(e["ended_at"])
        time.sleep(4)
        segs = db.query("SELECT start_at, end_at, path FROM segments WHERE camera_id = 1 ORDER BY start_at")
        assert len(segs) >= 6, len(segs)
        first, last = from_db(segs[0]["start_at"]), from_db(segs[-1]["end_at"])
        assert (start - first).total_seconds() >= 3.5 and (last - end).total_seconds() >= 3.5, f"avant/après insuffisants : {first} {start} {end} {last}"
        ok = [s for s in segs if from_db(s["start_at"]) <= end]
        assert all(abs((from_db(b["start_at"]) - from_db(a["end_at"])).total_seconds()) < 1.5 for a, b in zip(ok, ok[1:])), "segments non contigus"
        for s in segs[:3]:
            dur, codec, width = probe(root / s["path"])
            assert codec == "h264" and width == 1280 and 0.5 < dur < 4
        dur, codec, _ = probe(root / e["clip_path"])
        assert codec == "h264" and (end - start).total_seconds() + 5 + 6 - 5 <= dur <= (end - start).total_seconds() + 5 + 6 + 5, dur
    finally:
        stop.set()
        stop_all(motion, rec, ring)


def test_mouvement_ininterrompu_decoupe_en_evenements_de_10_minutes(db, tmp_path):
    from nvr_core.events import MAX_EVENT_S
    root = tmp_path / "v"
    (root / "rec").mkdir(parents=True)
    ev = EventManager(db, str(root), True, lambda cam: None, None, segment_s=3)      # volume absent (pas de témoin) : aucun fichier, seule la base nous intéresse
    ev.configure(1, DetectCfg(enabled=True), 5, 15)
    t = 1_800_000_000.0
    first = ev.start(1, t, 0.05, None)
    ev.rollover(1, t + MAX_EVENT_S - 1)
    assert db.one("SELECT COUNT(*) AS n FROM events")["n"] == 1 and ev.open[1] == first      # pas encore
    ev.rollover(1, t + MAX_EVENT_S + 1)
    rows = db.query("SELECT id, started_at, ended_at FROM events ORDER BY id")
    assert len(rows) == 2 and rows[0]["ended_at"] is not None and rows[1]["ended_at"] is None and ev.open[1] == rows[1]["id"]
    assert from_db(rows[0]["ended_at"]) == from_db(rows[1]["started_at"])                    # sans trou entre les deux
    ev.close_all(t + MAX_EVENT_S + 5)
    assert 1 not in ev.open and 1 not in ev.open_since


# ---- cadre rouge autour du mouvement ------------------------------------------------------------------------------------------------------------------

def _gray_jpeg(tmp_path, w=640, h=360):
    f = tmp_path / "g.jpg"
    subprocess.run(["ffmpeg", "-hide_banner", "-loglevel", "error", "-y", "-f", "lavfi", "-i", f"color=c=0x808080:s={w}x{h}:d=1", "-frames:v", "1", str(f)], check=True)
    return f.read_bytes()


def _rgb(path, x, y, w=640, h=360):
    raw = subprocess.run(["ffmpeg", "-hide_banner", "-loglevel", "error", "-i", str(path), "-f", "rawvideo", "-pix_fmt", "rgb24", "-"], capture_output=True, check=True).stdout
    i = (y * w + x) * 3
    return raw[i], raw[i + 1], raw[i + 2]


def test_image_annotee_cadre_rouge_original_intact_et_purge(db, tmp_path):
    import hashlib
    from datetime import datetime, timedelta
    from nvr_core.retention import purge_expired
    jpg = _gray_jpeg(tmp_path)
    root = tmp_path / "nvr"; (root / "rec").mkdir(parents=True); (root / ".nvr-volume").write_text("x")
    ev = EventManager(db, str(root), False, lambda cam: jpg, None, segment_s=3)
    ev.configure(1, DetectCfg(enabled=True), 5, 15)
    eid = ev.start(1, time.time(), 0.05, [0.25, 0.30, 0.30, 0.40])
    row = wait(lambda: (lambda r: r if r and r["bbox_image_path"] else None)(db.one("SELECT image_path, thumb_path, bbox_image_path FROM events WHERE id = ?", (eid,))), 20)
    assert row, "image annotée absente"
    orig, boxed = root / row["image_path"], root / row["bbox_image_path"]
    assert row["bbox_image_path"].endswith("_b.jpg") and boxed.is_file()
    assert hashlib.sha256(orig.read_bytes()).hexdigest() == hashlib.sha256(jpg).hexdigest()           # l'original n'a pas changé d'un octet
    r, g, b = _rgb(boxed, int(640 * 0.25) + 1, int(360 * 0.30) + 40)                                    # sur le bord gauche du cadre
    assert r > 200 and g < 90 and b < 90, (r, g, b)                                                     # rouge
    assert max(abs(c - 128) for c in _rgb(boxed, 20, 20)) < 12                                          # hors du cadre : inchangé
    assert max(abs(c - 128) for c in _rgb(boxed, int(640 * 0.40), int(360 * 0.50))) < 12                # l'intérieur reste visible (contour seulement)
    # purge : l'image annotée part avec l'événement
    db.execute("UPDATE events SET started_at = ? WHERE id = ?", ("2000-01-01 00:00:00.000", eid))
    purge_expired(db, str(root), datetime.now(timezone.utc), 7, require_mount=False)
    assert not boxed.exists() and not orig.exists() and db.one("SELECT id FROM events WHERE id = ?", (eid,)) is None


def test_pas_de_cadre_sans_position_fiable(db, tmp_path):
    jpg = _gray_jpeg(tmp_path)
    root = tmp_path / "nvr"; (root / "rec").mkdir(parents=True); (root / ".nvr-volume").write_text("x")
    ev = EventManager(db, str(root), False, lambda cam: jpg, None, segment_s=3)
    ev.configure(1, DetectCfg(enabled=True), 5, 15)
    eid = ev.start(1, time.time(), 0.05, None)
    assert wait(lambda: db.one("SELECT image_path FROM events WHERE id = ?", (eid,))["image_path"], 20)
    assert db.one("SELECT bbox_image_path FROM events WHERE id = ?", (eid,))["bbox_image_path"] is None
    eid2 = ev.start(1, time.time() + 1, 0.05, [0.9, 0.9, 0.5, 0.5])                                     # cadre qui sort de l'image : refusé
    wait(lambda: db.one("SELECT image_path FROM events WHERE id = ?", (eid2,))["image_path"], 20)
    assert db.one("SELECT bbox_image_path FROM events WHERE id = ?", (eid2,))["bbox_image_path"] is None


def test_cadre_recalcule_dans_l_image_ou_supprime_si_l_image_est_trop_tardive(db, tmp_path):
    jpg = _gray_jpeg(tmp_path)
    root = tmp_path / "nvr"; (root / "rec").mkdir(parents=True); (root / ".nvr-volume").write_text("x")
    ev = EventManager(db, str(root), False, lambda cam: jpg, None, segment_s=3)
    ev.configure(1, DetectCfg(enabled=True), 5, 15)
    ev.locator = lambda cam, j: [0.6, 0.2, 0.2, 0.3]                                                     # position dans l'image
    eid = ev.start(1, time.time(), 0.05, [0.1, 0.1, 0.1, 0.1])                                          # position à l'instant de la détection
    row = wait(lambda: (lambda r: r if r and r["bbox_image_path"] else None)(db.one("SELECT bbox, bbox_image_path FROM events WHERE id = ?", (eid,))), 20)
    assert row and json.loads(row["bbox"]) == [0.6, 0.2, 0.2, 0.3]                                       # c'est celui de l'image qui est gardé et dessiné
    ev.locator = lambda cam, j: None                                                                     # localisation impossible
    eid2 = ev.start(1, time.time() - 5, 0.05, [0.1, 0.1, 0.1, 0.1])                                     # image prise 5 s après la détection : ancien cadre faux
    assert wait(lambda: db.one("SELECT image_path FROM events WHERE id = ?", (eid2,))["image_path"], 20)
    time.sleep(0.3)
    assert db.one("SELECT bbox, bbox_image_path FROM events WHERE id = ?", (eid2,)) == {"bbox": None, "bbox_image_path": None} or dict(db.one("SELECT bbox, bbox_image_path FROM events WHERE id = ?", (eid2,))) == {"bbox": None, "bbox_image_path": None}
    eid3 = ev.start(1, time.time(), 0.05, [0.1, 0.1, 0.1, 0.1])                                         # image quasi simultanée : le cadre de la détection est encore bon
    assert wait(lambda: db.one("SELECT bbox_image_path FROM events WHERE id = ?", (eid3,))["bbox_image_path"], 20)
    assert json.loads(db.one("SELECT bbox FROM events WHERE id = ?", (eid3,))["bbox"]) == [0.1, 0.1, 0.1, 0.1]
