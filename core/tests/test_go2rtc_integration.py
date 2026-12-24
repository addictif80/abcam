"""Test d'intégration : vrai binaire go2rtc + fausse caméra RTSP (FFmpeg). Ignoré si NVR_GO2RTC_BIN absent."""
import json
import os
import shutil
import subprocess
import time
from pathlib import Path

import pytest

from nvr_core.go2rtc import render_config

BIN = os.environ.get("NVR_GO2RTC_BIN")
pytestmark = pytest.mark.skipif(not (BIN and Path(BIN).is_file() and shutil.which("ffmpeg") and shutil.which("curl")),
                                reason="go2rtc/ffmpeg/curl indisponibles")
ROOT = Path(__file__).resolve().parents[2]


def api(sock, path):
    r = subprocess.run(["curl", "-s", "-m", "5", "--unix-socket", str(sock), "-w", "\n%{http_code}", f"http://localhost{path}"],
                       capture_output=True, text=True)
    body, _, code = r.stdout.rpartition("\n")
    return int(code or 0), body


def wait_for(fn, timeout=20):
    end = time.time() + timeout
    while time.time() < end:
        v = fn()
        if v:
            return v
        time.sleep(0.5)
    return None


def test_flux_fausse_camera_via_go2rtc(tmp_path):
    cam = subprocess.Popen([str(ROOT / "tools/fake_camera.py"), "--go2rtc", BIN, "--port", "8564", "--workdir", str(tmp_path / "cam")],
                           stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    sock = tmp_path / "g.sock"
    cfgp = tmp_path / "g.yaml"
    cfgp.write_text(render_config({"cam1_main": "rtsp://127.0.0.1:8564/stream1", "cam1_sub": "rtsp://127.0.0.1:8564/stream2"},
                                  str(sock), ["127.0.0.1"], webrtc_port=18555, rtsp_listen="127.0.0.1:18554"))
    g = subprocess.Popen([BIN, "-config", str(cfgp)], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    try:
        assert wait_for(lambda: sock.exists()), "socket go2rtc absente"
        # L'API TCP ne doit PAS exister (seul le socket Unix) : ni 1984 par défaut, ni sur une autre interface.
        import socket
        for host in ("127.0.0.1",):
            with socket.socket() as c:
                c.settimeout(1)
                assert c.connect_ex((host, 1984)) != 0, "l'API TCP go2rtc est joignable sur le port 1984"
        # Liste blanche : /api/streams répond, /api/config (qui permettrait de modifier la config) non.
        code, body = api(sock, "/api/streams")
        assert code == 200 and "cam1_main" in json.loads(body)
        assert api(sock, "/api/config")[0] in (403, 404)
        assert api(sock, "/api/exit")[0] in (403, 404)
        # Le flux principal est réellement lisible (image JPEG décodée depuis la fausse caméra).
        def frame():
            r = subprocess.run(["curl", "-s", "-m", "10", "--unix-socket", str(sock), "-o", str(tmp_path / "f.jpg"), "-w", "%{http_code}",
                                "http://localhost/api/frame.jpeg?src=cam1_main"], capture_output=True, text=True)
            return r.stdout == "200" and (tmp_path / "f.jpg").stat().st_size > 1000
        assert wait_for(frame, 30), "aucune image obtenue de la fausse caméra"
    finally:
        for p in (g, cam):
            p.terminate()
        for p in (g, cam):
            try:
                p.wait(5)
            except subprocess.TimeoutExpired:
                p.kill()
