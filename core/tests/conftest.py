"""Schéma de test = les VRAIES migrations Laravel (aucune copie à maintenir : pas de dérive possible entre le PHP et le Python)."""
import os
import shutil
import subprocess
import sys
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT))


@pytest.fixture(scope="session")
def schema_file(tmp_path_factory):
    if not shutil.which("php") or not (ROOT / "app/vendor/autoload.php").is_file():
        pytest.skip("php/vendor indisponibles : schéma Laravel non constructible")
    f = tmp_path_factory.mktemp("schema") / "schema.sqlite"
    f.touch()
    env = {**os.environ, "DB_CONNECTION": "sqlite", "DB_DATABASE": str(f), "APP_ENV": "local", "SESSION_DRIVER": "file", "CACHE_STORE": "file"}
    r = subprocess.run(["php", "artisan", "migrate", "--force", "--no-interaction"], cwd=ROOT / "app", env=env, capture_output=True, text=True)
    assert r.returncode == 0, r.stdout + r.stderr
    return f


@pytest.fixture(scope="session")
def mysql_ready():
    """Essai contre un VRAI MariaDB si NVR_TEST_MYSQL=socket (le compte `nvr-core` y est créé avec les mêmes droits minimaux que install.sh)."""
    sock = os.environ.get("NVR_TEST_MYSQL")
    if not sock:
        return None
    env = {**os.environ, "DB_CONNECTION": "mariadb", "DB_SOCKET": sock, "DB_USERNAME": "root", "DB_PASSWORD": "", "DB_DATABASE": "nvr", "APP_ENV": "local", "SESSION_DRIVER": "file", "CACHE_STORE": "file"}
    r = subprocess.run(["php", "artisan", "migrate:fresh", "--force", "--no-interaction"], cwd=ROOT / "app", env=env, capture_output=True, text=True)
    assert r.returncode == 0, r.stdout + r.stderr
    from nvr_core.db import Db
    admin = Db(f"mysql:socket={sock},user=root,db=nvr")
    admin.execute("CREATE USER IF NOT EXISTS 'nvr-core'@'localhost' IDENTIFIED BY 'testpw'")
    for g in ("SELECT ON nvr.cameras", "SELECT ON nvr.settings", "SELECT, INSERT, UPDATE, DELETE ON nvr.segments", "SELECT, INSERT, UPDATE, DELETE ON nvr.events",
              "SELECT, INSERT, UPDATE ON nvr.ai_usage", "SELECT, INSERT, DELETE ON nvr.ai_log", "SELECT, INSERT, UPDATE ON nvr.ai_state"):
        admin.execute(f"GRANT {g} TO 'nvr-core'@'localhost'")
    return sock, admin


@pytest.fixture
def db(schema_file, tmp_path, mysql_ready):
    from nvr_core.db import Db
    if mysql_ready:
        sock, admin = mysql_ready
        for t in ("ai_state", "ai_log", "ai_usage", "exports", "bookmarks", "events", "segments", "cameras"):
            admin.execute(f"DELETE FROM {t}")
        for i, (n, ip) in enumerate((("Entrée", "192.168.1.21"), ("Jardin", "192.168.1.22")), 1):
            admin.execute("INSERT INTO cameras (id, name, ip, credentials, created_at, updated_at) VALUES (?, ?, ?, 'x', NOW(), NOW())", (i, n, ip))
        return Db(f"mysql:socket={sock},user=nvr-core,password=testpw,db=nvr")        # connexion à droits minimaux
    f = tmp_path / "t.sqlite"
    shutil.copy(schema_file, f)
    d = Db(f"sqlite:{f}")
    d.execute("INSERT INTO cameras (id, name, ip, credentials, created_at, updated_at) VALUES (1, 'Entrée', '192.168.1.21', 'x', datetime('now'), datetime('now'))")
    d.execute("INSERT INTO cameras (id, name, ip, credentials, created_at, updated_at) VALUES (2, 'Jardin', '192.168.1.22', 'x', datetime('now'), datetime('now'))")
    return d


@pytest.fixture
def stream_stack(tmp_path):
    """Vraie fausse caméra (H.264) → vrai go2rtc qui la republie en RTSP local (comme en production). Ignoré sans binaire go2rtc."""
    import time
    from nvr_core.go2rtc import render_config
    binp = os.environ.get("NVR_GO2RTC_BIN")
    if not (binp and Path(binp).is_file() and shutil.which("ffmpeg")):
        pytest.skip("go2rtc/ffmpeg indisponibles")
    cam = subprocess.Popen([str(ROOT / "tools/fake_camera.py"), "--go2rtc", binp, "--port", "8584", "--workdir", str(tmp_path / "cam")], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    sock = tmp_path / "g.sock"
    cfg = render_config({"cam1_main": "rtsp://127.0.0.1:8584/stream1", "cam2_main": "rtsp://127.0.0.1:8584/stream1"}, str(sock), ["127.0.0.1"], webrtc_port=18757, rtsp_listen="127.0.0.1:18756")
    g = subprocess.Popen([binp, "-config", cfg], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, cwd=tmp_path)
    for _ in range(100):
        if sock.exists():
            break
        time.sleep(0.1)
    time.sleep(1.5)
    yield 18756
    for p in (g, cam):
        p.terminate()
    for p in (g, cam):
        try:
            p.wait(5)
        except subprocess.TimeoutExpired:
            p.kill()


@pytest.fixture(scope="session")
def scene_files(tmp_path_factory):
    d = tmp_path_factory.mktemp("scene")
    subprocess.run([sys.executable, str(ROOT / "tools/make_scene.py"), str(d / "main.mp4"), str(d / "sub.mp4")], check=True)
    return d


@pytest.fixture
def motion_stack(tmp_path, scene_files):
    """Caméra simulée qui bouge par intermittence (10 s fixe, 10 s de mouvement) → go2rtc réel, flux principal ET secondaire."""
    import time
    from nvr_core.go2rtc import render_config
    binp = os.environ.get("NVR_GO2RTC_BIN")
    if not (binp and Path(binp).is_file() and shutil.which("ffmpeg")):
        pytest.skip("go2rtc/ffmpeg indisponibles")
    cam = subprocess.Popen([str(ROOT / "tools/fake_camera.py"), "--go2rtc", binp, "--port", "8594", "--workdir", str(tmp_path / "cam"),
                            "--scene-main", str(scene_files / "main.mp4"), "--scene-sub", str(scene_files / "sub.mp4")], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    sock = tmp_path / "g.sock"
    cfg = render_config({"cam1_main": "rtsp://127.0.0.1:8594/stream1", "cam1_sub": "rtsp://127.0.0.1:8594/stream2"}, str(sock), ["127.0.0.1"], webrtc_port=18759, rtsp_listen="127.0.0.1:18758")
    g = subprocess.Popen([binp, "-config", cfg], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, cwd=tmp_path)
    for _ in range(100):
        if sock.exists():
            break
        time.sleep(0.1)
    time.sleep(1.5)
    yield {"rtsp_port": 18758, "sock": str(sock)}
    for p in (g, cam):
        p.terminate()
    for p in (g, cam):
        try:
            p.wait(5)
        except subprocess.TimeoutExpired:
            p.kill()


@pytest.fixture(scope="session")
def smb_server(tmp_path_factory):
    """Vrai serveur Samba local (tools/smb/smbd.sh) : utilisateur nvrtest / Test-Passw0rd, partages sauvegardes et autre. Ignoré sans smbd ou sans droits root."""
    if not shutil.which("smbd") or os.geteuid() != 0:
        pytest.skip("smbd / root indisponibles")
    d = tmp_path_factory.mktemp("smb")
    import socket
    with socket.socket() as sk:
        sk.bind(("127.0.0.1", 0))
        port = sk.getsockname()[1]
    r = subprocess.run([str(ROOT / "tools/smb/smbd.sh"), "start", str(d), str(port)], capture_output=True, text=True)
    if r.returncode != 0:
        pytest.skip("smbd ne démarre pas : " + r.stderr[-200:])
    yield {"host": "127.0.0.1", "port": port, "user": "nvrtest", "password": "Test-Passw0rd", "dir": d}
    subprocess.run([str(ROOT / "tools/smb/smbd.sh"), "stop", str(d)])


@pytest.fixture
def smb_strict(tmp_path_factory):
    """Fabrique de serveurs Samba « stricts » (SMB3 imposé, chiffrement SMB imposé, signature imposée) : ce sont ces réglages qui font échouer les clients SMB anciens."""
    if not shutil.which("smbd") or os.geteuid() != 0:
        pytest.skip("smbd / root indisponibles")
    started = []

    def make(extra: str):
        d = tmp_path_factory.mktemp("smbs")
        import socket
        with socket.socket() as sk:
            sk.bind(("127.0.0.1", 0))
            port = sk.getsockname()[1]
        r = subprocess.run([str(ROOT / "tools/smb/smbd.sh"), "start", str(d), str(port)], capture_output=True, text=True, env={**os.environ, "SMB_EXTRA": "   " + extra})
        if r.returncode != 0:
            pytest.skip("smbd ne démarre pas : " + r.stderr[-200:])
        started.append(d)
        return {"host": "127.0.0.1", "port": port, "user": "nvrtest", "password": "Test-Passw0rd", "dir": d}
    yield make
    for d in started:
        subprocess.run([str(ROOT / "tools/smb/smbd.sh"), "stop", str(d)])
