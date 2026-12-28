import pytest
import json as yaml

from nvr_core.go2rtc import InvalidCamera, build_rtsp_url, render_config, stream_name


def test_url_encode_les_identifiants():
    u = build_rtsp_url("192.168.10.21", 554, "stream1", "cam user", "p@ss:/w?rd")
    assert u == "rtsp://cam%20user:p%40ss%3A%2Fw%3Frd@192.168.10.21:554/stream1"


@pytest.mark.parametrize("ip", ["8.8.8.8", "127.0.0.1", "169.254.1.1", "evil.example.com", "::1", "192.168.1.1/../x"])
def test_refuse_ip_non_privee(ip):
    with pytest.raises(InvalidCamera):
        build_rtsp_url(ip, 554, "stream1", "u", "p")


@pytest.mark.parametrize("path", ["../etc", "a b", "stream1?x=1", "a;b", ""])
def test_refuse_chemin(path):
    with pytest.raises(InvalidCamera):
        build_rtsp_url("192.168.1.2", 554, path, "u", "p")


def test_config_exec_impossible():
    for bad in ["exec:ffmpeg -i x", "ffmpeg:x", "http://x", "rtsp://a b/", "rtsp://x/{input}"]:
        with pytest.raises(InvalidCamera):
            render_config({"cam1_main": bad}, "/run/g.sock", [])
    with pytest.raises(InvalidCamera):
        render_config({"../etc": "rtsp://192.168.1.2/s"}, "/run/g.sock", [])


def test_config_rendue():
    cfg = yaml.loads(render_config({stream_name(3, "sub"): "rtsp://u:p@192.168.1.2:554/stream2"},
                                       "/run/nvr/g.sock", ["192.168.1.50", "100.64.0.5"]))
    assert cfg["api"]["unix_listen"] == "/run/nvr/g.sock"
    assert "/api/ws" in cfg["api"]["allow_paths"] and "/api/config" not in cfg["api"]["allow_paths"]
    assert cfg["webrtc"]["candidates"] == ["192.168.1.50:8555", "100.64.0.5:8555"]
    assert cfg["rtsp"]["listen"].startswith("127.0.0.1")
    assert list(cfg["streams"]) == ["cam3_sub"]


def test_candidat_invalide():
    with pytest.raises(ValueError):
        render_config({}, "/run/g.sock", ["pas-une-ip"])


def test_detection_candidats():
    from nvr_core.go2rtc import detect_candidates
    out = ("1: lo    inet 127.0.0.1/8 scope host lo\n"
           "2: eth0    inet 192.168.1.50/24 brd 192.168.1.255 scope global eth0\n"
           "3: eth1    inet 203.0.113.9/24 scope global eth1\n"
           "4: tailscale0    inet 100.101.102.103/32 scope global tailscale0\n"
           "5: eth0    inet 169.254.3.4/16 scope link eth0\n")
    assert detect_candidates(out) == ["192.168.1.50", "100.101.102.103"]


def test_ip_documentation_refusee():
    import pytest as _p
    from nvr_core.go2rtc import InvalidCamera as IC, build_rtsp_url as b
    with _p.raises(IC):
        b("203.0.113.9", 554, "stream1", "u", "p")


def test_api_tcp_desactivee():
    cfg = yaml.loads(render_config({}, "/run/nvr/g.sock", []))
    assert cfg["api"]["listen"] == ""


def test_aucun_serveur_stun_public_par_defaut():
    """go2rtc contacte sinon un serveur STUN public (Google) : tout doit rester sur le réseau local / Tailscale."""
    import json
    cfg = json.loads(render_config({"cam1_main": "rtsp://u:p@192.168.1.21/stream1"}, "/run/nvr/g.sock", ["192.168.1.5"]))
    assert cfg["webrtc"]["ice_servers"] == [] and cfg["webrtc"]["candidates"] == ["192.168.1.5:8555"]
