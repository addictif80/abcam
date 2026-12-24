import json
import subprocess
import threading
import time

from nvr_core import __main__ as m
from nvr_core.api import Config, Service


def test_sante_via_socket_unix(tmp_path, monkeypatch):
    monkeypatch.setenv("NVR_STORAGE_ROOT", str(tmp_path / "pas-monte"))
    sock = tmp_path / "c.sock"
    threading.Thread(target=m.serve, args=(Service(Config()), str(sock)), daemon=True).start()
    for _ in range(50):
        if sock.exists():
            break
        time.sleep(0.05)
    r = subprocess.run(["curl", "-s", "--unix-socket", str(sock), "http://x/health"], capture_output=True, text=True)
    d = json.loads(r.stdout)
    assert d["ok"] is True and d["storage_ready"] is False
    r = subprocess.run(["curl", "-s", "-o", "/dev/null", "-w", "%{http_code}", "--unix-socket", str(sock), "http://x/nope"], capture_output=True, text=True)
    assert r.stdout == "404"
