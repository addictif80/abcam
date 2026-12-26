import json
import os
import shutil
import subprocess
import time
from pathlib import Path

import pytest

from nvr_core import discovery, onvif, rtsp
from nvr_core.api import Config, Service
from nvr_core.g2api import G2Error, Go2rtc, Syncer
from nvr_core.go2rtc import render_config

BIN = os.environ.get("NVR_GO2RTC_BIN")
needs_g2 = pytest.mark.skipif(not (BIN and Path(BIN).is_file()), reason="go2rtc indisponible")


def cfg_for(tmp_path, subnets=("192.168.1.0/24",)):
    rt = tmp_path / "runtime.json"
    rt.write_text(json.dumps({"scan_subnets": list(subnets)}))
    os.environ["NVR_RUNTIME_JSON"] = str(rt)
    os.environ["NVR_STORAGE_ROOT"] = str(tmp_path)
    return Config()


def wait(fn, t=10):
    end = time.time() + t
    while time.time() < end:
        if fn():
            return True
        time.sleep(0.1)
    return False


def test_scan_refuse_hors_sous_reseaux_autorises(tmp_path):
    s = Service(cfg_for(tmp_path), scanner=lambda n, p: [])
    assert s.dispatch("POST", "/scan", {"subnets": ["192.168.2.0/24"]})[0] == 400
    assert s.dispatch("POST", "/scan", {"subnets": ["8.8.8.0/24"]})[0] == 400
    assert s.dispatch("POST", "/scan", {"subnets": ["10.0.0.0/8"]})[0] == 400


def test_scan_cycle_et_une_seule_recherche_a_la_fois(tmp_path):
    import threading
    gate = threading.Event()
    s = Service(cfg_for(tmp_path), scanner=lambda n, p: (gate.wait(5), [{"ip": "192.168.1.21"}])[1])
    code, r = s.dispatch("POST", "/scan", {})  # sous-réseaux par défaut = ceux de l'admin
    assert code == 202
    assert s.dispatch("POST", "/scan", {})[0] == 400  # déjà en cours
    assert s.dispatch("GET", "/scan/" + r["job_id"], {})[1]["state"] == "running"
    gate.set()
    assert wait(lambda: s.dispatch("GET", "/scan/" + r["job_id"], {})[1]["state"] == "done")
    assert s.dispatch("GET", "/scan/" + r["job_id"], {})[1]["results"] == [{"ip": "192.168.1.21"}]
    assert s.dispatch("GET", "/scan/inconnu", {})[0] == 404


def test_scan_echec_n_arrete_pas_le_service(tmp_path):
    def boom(n, p):
        raise RuntimeError("secret interne ne doit pas fuiter")
    s = Service(cfg_for(tmp_path), scanner=boom)
    _, r = s.dispatch("POST", "/scan", {})
    assert wait(lambda: s.dispatch("GET", "/scan/" + r["job_id"], {})[1]["state"] == "failed")
    assert "secret" not in json.dumps(s.dispatch("GET", "/scan/" + r["job_id"], {})[1])


def test_probe_controle_les_adresses_et_n_essaie_qu_une_fois(tmp_path, monkeypatch):
    calls = []
    monkeypatch.setattr(rtsp, "describe", lambda ip, port, path, u, p, **k: calls.append((path, u)) or {"status": 200, "ok": True, "video": "H264", "audio": None})
    monkeypatch.setattr(onvif, "get_device_information", lambda *a, **k: {"model": "C520WS"})
    s = Service(cfg_for(tmp_path))
    assert s.dispatch("POST", "/probe", {"ip": "192.168.9.9", "username": "u", "password": "p"})[0] == 403   # hors sous-réseaux
    assert s.dispatch("POST", "/probe", {"ip": "127.0.0.1", "username": "u", "password": "p"})[0] == 403
    code, r = s.dispatch("POST", "/probe", {"ip": "192.168.1.21", "username": "cam", "password": "pw"})
    assert code == 200 and r["ok"] and r["device"] == {"model": "C520WS"} and calls == [("stream1", "cam"), ("stream2", "cam")]


def test_probe_sans_identifiant_n_appelle_pas_onvif(tmp_path, monkeypatch):
    monkeypatch.setattr(rtsp, "describe", lambda *a, **k: {"status": 401, "ok": False, "video": None, "audio": None})
    called = []
    monkeypatch.setattr(onvif, "get_device_information", lambda *a, **k: called.append(1))
    s = Service(cfg_for(tmp_path))
    code, r = s.dispatch("POST", "/probe", {"ip": "192.168.1.21"})
    # Sans identifiant : une seule requête anonyme, résultat « authentification requise », aucun appel ONVIF.
    assert (code, called, r["auth_failed"], r["ok"]) == (200, [], True, False)


def test_probe_chemin_invalide(tmp_path):
    s = Service(cfg_for(tmp_path))
    code, r = s.dispatch("POST", "/probe", {"ip": "192.168.1.21", "username": "u", "password": "p", "main_path": "../x"})
    assert code == 400


@pytest.fixture
def g2(tmp_path):
    sock = tmp_path / "g.sock"
    cfg = render_config({}, str(sock), ["127.0.0.1"], webrtc_port=18556, rtsp_listen="127.0.0.1:18555")
    def start():
        return subprocess.Popen([BIN, "-config", cfg], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, cwd=tmp_path)
    p = start()
    assert wait(lambda: sock.exists())
    holder = {"p": p, "start": start, "sock": sock}
    yield holder
    holder["p"].terminate(); holder["p"].wait(5)


CAM = lambda i, ip="192.168.1.2%d", **k: {"id": i, "ip": ip % i if "%d" in ip else ip, "rtsp_port": 554, "stream_main_path": "stream1", "stream_sub_path": "stream2",
                                       "username": "cam", "password": "p@ss/word", "enabled": True, **k}


@needs_g2
def test_sync_ajout_modification_suppression_et_redemarrage(g2, tmp_path):
    api = Go2rtc(str(g2["sock"]))
    sy = Syncer(api)
    r = sy.sync([CAM(1), CAM(2)])
    assert r == {"added": 4, "updated": 0, "removed": 0, "streams": 4}
    assert api.names() == {"cam1_main", "cam1_sub", "cam2_main", "cam2_sub"}
    assert sy.sync([CAM(1), CAM(2)]) == {"added": 0, "updated": 0, "removed": 0, "streams": 4}   # idempotent
    # changement d'IP de la caméra 1, caméra 2 désactivée
    r = sy.sync([CAM(1, ip="192.168.1.50"), CAM(2, enabled=False)])
    assert r["updated"] == 2 and r["removed"] == 2 and api.names() == {"cam1_main", "cam1_sub"}
    # go2rtc redémarre (perte de l'état en mémoire) : la synchro suivante reconstruit tout
    g2["p"].terminate(); g2["p"].wait(5)
    g2["sock"].unlink(missing_ok=True)
    g2["p"] = g2["start"]()
    assert wait(lambda: g2["sock"].exists()) and wait(lambda: api.names() == set())
    assert sy.sync([CAM(1, ip="192.168.1.50")])["streams"] == 2 and api.names() == {"cam1_main", "cam1_sub"}


@needs_g2
def test_aucun_identifiant_n_est_ecrit_sur_disque(g2, tmp_path):
    api = Go2rtc(str(g2["sock"]))
    Syncer(api).sync([CAM(1)])
    leaked = [str(f) for f in tmp_path.rglob("*") if f.is_file() and b"p@ss" in f.read_bytes() or (f.is_file() and b"p%40ss" in f.read_bytes())]
    assert leaked == []


@needs_g2
def test_sync_ignore_camera_invalide_sans_bloquer_les_autres(g2):
    api = Go2rtc(str(g2["sock"]))
    bad = [CAM(1, ip="8.8.8.8"), {"id": 2}, CAM(3)]
    assert Syncer(api).sync(bad)["streams"] == 2 and api.names() == {"cam3_main", "cam3_sub"}


@needs_g2
def test_refuse_les_sources_dangereuses(g2):
    api = Go2rtc(str(g2["sock"]))
    for bad in ("exec:id", "ffmpeg:x", "http://169.254.169.254/"):
        with pytest.raises(Exception):
            api.put("cam9_main", bad)
    assert api.names() == set()


@needs_g2
def test_instantane_via_go2rtc(g2, tmp_path):
    cam = subprocess.Popen([str(Path(__file__).resolve().parents[2] / "tools/fake_camera.py"), "--go2rtc", BIN, "--port", "8574", "--workdir", str(tmp_path / "cam")],
                           stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    try:
        api = Go2rtc(str(g2["sock"]))
        time.sleep(1.5)
        api.put("probe_" + "a" * 16, "rtsp://127.0.0.1:8574/stream1")
        jpg = None
        for _ in range(10):
            jpg = api.frame_jpeg("probe_" + "a" * 16)
            if jpg:
                break
            time.sleep(1)
        assert jpg and jpg[:2] == b"\xff\xd8"
        api.delete("probe_" + "a" * 16)
        assert api.names() == set()
    finally:
        cam.terminate()


# --- PTZ via l'API du service -----------------------------------------------------------------------------------------
from tests.fakes import FakePtzCamera  # noqa: E402


def svc_with_cam(tmp_path, cam_port, **extra):
    s = Service(cfg_for(tmp_path, subnets=("127.0.0.0/8",)), scanner=lambda n, p: [])
    s.g2 = Go2rtc("/nonexistent"); s.syncer = Syncer(s.g2)
    s.cams = {1: {"id": 1, "ip": "127.0.0.1", "onvif_port": cam_port, "username": "cam", "password": "secret", "enabled": True, **extra}}
    return s


def test_ptz_api_cycle(tmp_path):
    c = FakePtzCamera()
    try:
        s = svc_with_cam(tmp_path, c.port)
        assert s.dispatch("GET", "/ptz/1/caps", {})[1]["pan_tilt"] is True
        assert s.dispatch("POST", "/ptz/1/move", {"pan": 0.5, "tilt": -0.2, "zoom": 0.1})[0] == 200
        assert c.state["moves"][-1]["pan"] == 0.5
        assert s.dispatch("POST", "/ptz/1/stop", {})[0] == 200 and c.state["stops"] == 1
        code, r = s.dispatch("POST", "/ptz/1/preset", {"name": "Portail"})
        assert code == 200 and s.dispatch("GET", "/ptz/1/presets", {})[1]["presets"] == [{"token": r["token"], "name": "Portail"}]
        assert s.dispatch("POST", "/ptz/1/goto", {"token": r["token"], "speed": 0.4})[0] == 200 and c.state["goto"] == [r["token"]]
        assert s.dispatch("POST", "/ptz/1/preset/delete", {"token": r["token"]})[0] == 200
        assert s.dispatch("POST", "/ptz/1/sethome", {})[0] == 200 and s.dispatch("POST", "/ptz/1/home", {})[0] == 200
        assert 1 in s.last_manual
    finally:
        c.close()


def test_ptz_masque_ce_qui_n_est_pas_pris_en_charge(tmp_path):
    c = FakePtzCamera(pan_tilt=False, zoom=True, max_presets=0, home=False)
    try:
        s = svc_with_cam(tmp_path, c.port)
        assert s.dispatch("POST", "/ptz/1/move", {"pan": 1, "tilt": 1, "zoom": 0.5})[0] == 200
        assert (c.state["moves"][0]["pan"], c.state["moves"][0]["zoom"]) == (0.0, 0.5)     # pan/tilt ignorés, jamais envoyés
        for action in ("preset", "goto", "home", "sethome"):
            assert s.dispatch("POST", f"/ptz/1/{action}", {"name": "x", "token": "t"})[0] == 409
    finally:
        c.close()


def test_ptz_camera_inconnue_et_erreurs(tmp_path):
    c = FakePtzCamera()
    try:
        s = svc_with_cam(tmp_path, c.port, password="faux")
        assert s.dispatch("POST", "/ptz/2/stop", {})[0] == 404
        code, r = s.dispatch("POST", "/ptz/1/stop", {})
        assert code in (409, 502) and "faux" not in json.dumps(r)
        assert s.dispatch("POST", "/ptz/1/<script>", {})[0] == 404
    finally:
        c.close()


def test_corps_json_vide_en_liste_accepte(tmp_path):
    import threading, subprocess as sp
    from nvr_core import __main__ as m
    sock = tmp_path / "c.sock"
    threading.Thread(target=m.serve, args=(Service(cfg_for(tmp_path)), str(sock)), daemon=True).start()
    assert wait(lambda: sock.exists())
    for body, want in (("[]", "404"), ("{}", "404"), ("[1]", "400"), ("pas du json", "400")):
        r = sp.run(["curl", "-s", "-o", "/dev/null", "-w", "%{http_code}", "--unix-socket", str(sock), "-X", "POST", "http://x/ptz/9/stop", "-d", body], capture_output=True, text=True)
        assert r.stdout == want, (body, r.stdout)   # 404 = traité (caméra inconnue) ; 400 = JSON refusé


def test_ptz_status_et_evenement_suspend_la_patrouille(tmp_path):
    from nvr_core.patrol import parse_plan
    c = FakePtzCamera()
    try:
        s = svc_with_cam(tmp_path, c.port)
        s.patrols.set_plans({1: parse_plan({"patrols": [{"id": 1, "name": "Tour", "steps": [{"token": "p1", "dwell": 5}],
                                                         "windows": [{"days": [1, 2, 3, 4, 5, 6, 7], "start": "00:00", "end": "23:59"}]}], "resume_s": 30})})
        assert s.dispatch("GET", "/ptz/1/status", {})[1]["mode"] == "idle"
        s.patrols.tick()
        assert c.state["goto"] == ["p1"] and s.dispatch("GET", "/ptz/1/status", {})[1]["mode"] == "running"
        # un événement appelle une position et garde la main 120 s
        assert s.dispatch("POST", "/ptz/1/event", {"token": "alarm", "hold_s": 120})[0] == 200
        assert c.state["goto"][-1] == "alarm"
        s.patrols.tick()
        st = s.dispatch("GET", "/ptz/1/status", {})[1]
        assert st["mode"] == "suspended" and 100 <= st["resume_in"] <= 120
        # une commande manuelle (joystick) suspend aussi
        s.last_manual[1] = 0.0
        assert s.dispatch("POST", "/ptz/1/move", {"pan": 0.2})[0] == 200 and s.last_manual[1] > 0
    finally:
        c.close()


def test_api_ldap_configuration_invalide_et_erreurs_mappees(tmp_path):
    svc = Service(cfg_for(tmp_path))
    assert svc.dispatch("POST", "/ldap/authenticate", {"login": "a", "password": "b"})[0] == 400              # pas de configuration
    assert svc.dispatch("POST", "/ldap/test", {"config": {"host": "x"}})[0] == 400
    ok_cfg = {"host": "127.0.0.1", "port": 1, "security": "ldaps", "verify": False, "base_dn": "dc=t", "bind_dn": "uid=s,dc=t", "bind_password": "x", "user_base": "", "user_filter": "(uid={login})",
              "group_base": "", "groups": {"admin": "a", "user": "u", "viewer": "v"}, "attr_mail": "mail", "attr_name": "cn"}
    code, body = svc.dispatch("POST", "/ldap/test", {"config": ok_cfg})
    assert code == 503 and "impossible" in body["error"]                                                      # port fermé : indisponible, message lisible
    assert svc.dispatch("POST", "/ldap/authenticate", {"config": ok_cfg, "login": "a", "password": ""})[0] == 401          # mot de passe vide : refusé sans réseau
    assert svc.dispatch("POST", "/ldap/lookup", {"config": ok_cfg, "login": "*"})[0] == 404                                # identifiant invalide : introuvable
