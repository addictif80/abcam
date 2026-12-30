"""SON des caméras : ce que go2rtc fournit aux navigateurs (AAC par conversion automatique du PCM A-law des caméras), tampon glissant avec ou sans son, et indicateur « son »
des segments copiés pour un événement. Vraie caméra simulée (PCM A-law, comme une Tapo) et vrai go2rtc ; ignoré sans go2rtc / ffmpeg."""
import json
import os
import shutil
import subprocess
import time
from pathlib import Path

import pytest

from nvr_core.g2api import Go2rtc
from nvr_core.ring import Ring, audio_args

ROOT = Path(__file__).resolve().parents[2]


def wait(fn, t=40, step=0.5):
    end = time.time() + t
    while time.time() < end:
        v = fn()
        if v:
            return v
        time.sleep(step)
    return None


def streams(path: Path) -> list[str]:
    out = subprocess.run(["ffprobe", "-v", "error", "-show_entries", "stream=codec_type,codec_name", "-of", "json", str(path)], capture_output=True, text=True).stdout
    return sorted(f"{s['codec_type']}:{s['codec_name']}" for s in json.loads(out or "{}").get("streams", []))


@pytest.fixture
def audio_stack(tmp_path):
    """Caméra simulée AVEC son (sinus en PCM A-law 8 kHz) → go2rtc réel, comme en production (flux principal)."""
    from nvr_core.go2rtc import render_config
    binp = os.environ.get("NVR_GO2RTC_BIN")
    if not (binp and Path(binp).is_file() and shutil.which("ffmpeg") and shutil.which("ffprobe")):
        pytest.skip("go2rtc/ffmpeg indisponibles")
    cam = subprocess.Popen([str(ROOT / "tools/fake_camera.py"), "--go2rtc", binp, "--port", "8596", "--workdir", str(tmp_path / "cam")], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    sock = tmp_path / "g.sock"
    cfg = render_config({"cam1_main": "rtsp://127.0.0.1:8596/stream1"}, str(sock), ["127.0.0.1"], webrtc_port=18761, rtsp_listen="127.0.0.1:18760")
    g = subprocess.Popen([binp, "-config", cfg], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, cwd=tmp_path)
    assert wait(lambda: sock.exists(), 10)
    time.sleep(2.0)
    yield {"rtsp_port": 18760, "sock": str(sock), "tmp": tmp_path}
    for p in (g, cam):
        p.terminate()
    for p in (g, cam):
        try:
            p.wait(5)
        except subprocess.TimeoutExpired:
            p.kill()


def test_arguments_du_son_du_tampon():
    assert audio_args(False) == ["-an"]
    a = audio_args(True)
    assert a[:2] == ["-map", "0:a:0?"] and "aac" in a and "-an" not in a                                  # « ? » : pas d'erreur si la caméra n'a pas de son


def test_go2rtc_convertit_le_son_de_la_camera_en_aac_pour_les_navigateurs(audio_stack, tmp_path):
    """Le lecteur MSE / HTTP demande de l'AAC : go2rtc convertit seul le PCM A-law de la caméra (ce dont dépend le son en direct hors WebRTC)."""
    g = Go2rtc(audio_stack["sock"])
    st, data = g._req("GET", "/api/stream.mp4", {"src": "cam1_main", "video": "h264", "audio": "aac"}, 12)
    assert st == 200 and len(data) > 1000
    f = tmp_path / "live.mp4"
    f.write_bytes(data)
    assert streams(f) == ["audio:aac", "video:h264"]


def test_tampon_sans_son_par_defaut_et_avec_son_si_la_camera_l_enregistre(audio_stack):
    ring = Ring(str(audio_stack["tmp"] / "ring"), audio_stack["rtsp_port"], keep_s=60)
    d = audio_stack["tmp"] / "ring" / "cam1"

    def closed():
        fs = sorted(d.glob("*.mp4")) if d.is_dir() else []
        return fs[:-1] if len(fs) >= 2 else []                                                           # le dernier fichier est en cours d'écriture

    try:
        ring.apply({1})                                                                                  # ancien appel (ensemble) : sans son
        assert wait(closed, 40), "aucun segment dans le tampon"
        assert streams(closed()[0]) == ["video:h264"]
        ring.apply({1: True})                                                                            # le réglage du son change : le tampon est relancé avec le son
        shutil.rmtree(d, ignore_errors=True)
        assert wait(closed, 40), "aucun segment avec son"
        assert streams(closed()[0]) == ["audio:aac", "video:h264"]
        assert ring.audio == {1: True}
        ring.apply({1: False})
        shutil.rmtree(d, ignore_errors=True)
        assert wait(closed, 40)
        assert streams(closed()[0]) == ["video:h264"] and ring.audio == {1: False}
    finally:
        ring.shutdown()


def test_segments_d_evenement_marques_avec_son(db, tmp_path):
    """Les segments copiés du tampon portent has_audio selon le réglage de la caméra (la relecture n'affiche le bouton son que pour eux)."""
    from datetime import datetime, timedelta, timezone

    from nvr_core.eventrec import EventRecorder
    T0 = datetime(2026, 12, 24, 10, 0, 0, tzinfo=timezone.utc)

    class FakeRing:
        def __init__(self, audio):
            self.audio = audio
            d = tmp_path / "fr"
            d.mkdir(exist_ok=True)
            self.items = []
            for i in range(10):
                p = d / f"{(T0 + timedelta(seconds=2 * i)).strftime('%Y%m%dT%H%M%SZ')}.mp4"
                p.write_bytes(b"x" * 50)
                self.items.append((T0 + timedelta(seconds=2 * i), T0 + timedelta(seconds=2 * i + 2), str(p)))

        def files(self, cam, w0, w1):
            return [i for i in self.items if i[0] < w1 and i[1] > w0]

    for audio, want in ((None, 0), ({1: False}, 0), ({1: True}, 1)):
        root = tmp_path / f"vol{want}{audio}"
        (root / "rec").mkdir(parents=True)
        (root / ".nvr-volume").write_text("x")
        db.execute("DELETE FROM segments")
        ring = FakeRing(audio)
        if audio is None:
            del ring.audio                                                                                # un tampon sans l'attribut (anciennes installations) : pas de son
        rec = EventRecorder(db, str(root), False, ring, lambda c: "event", can_write=lambda: True, clock=lambda: (T0 + timedelta(seconds=30)).timestamp())
        rec.on_start(1, (T0 + timedelta(seconds=10)).timestamp(), 4)
        rec.step()
        rows = db.query("SELECT has_audio FROM segments WHERE camera_id = 1")
        assert rows and all(r["has_audio"] == want for r in rows), (audio, rows)
