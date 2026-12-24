import socket

import pytest

from nvr_core import discovery, onvif, rtsp
from tests.fakes import FakeOnvif, FakeRtsp, FakeWsd, wsd_response


@pytest.fixture
def cam():
    c = FakeRtsp()
    yield c
    c.close()


def test_describe_digest_ok(cam):
    r = rtsp.describe("127.0.0.1", cam.port, "stream1", "cam", "secret")
    assert r == {"status": 200, "ok": True, "video": "H265", "audio": None}
    r2 = rtsp.describe("127.0.0.1", cam.port, "stream2", "cam", "secret")
    assert r2["ok"] and r2["video"] == "H264" and r2["audio"] == "PCMA"


def test_describe_mauvais_mot_de_passe_une_seule_tentative(cam):
    r = rtsp.describe("127.0.0.1", cam.port, "stream1", "cam", "faux")
    assert r["status"] == 401 and not r["ok"]
    # 1 requête sans auth + 1 avec les identifiants fournis : jamais plus (pas d'essai de mots de passe)
    assert len(cam.requests) == 2


def test_describe_sans_identifiant_ne_tente_rien(cam):
    r = rtsp.describe("127.0.0.1", cam.port, "stream1", "", "")
    assert r["status"] == 401 and len(cam.requests) == 1


def test_describe_chemin_inconnu_et_invalide(cam):
    assert rtsp.describe("127.0.0.1", cam.port, "inconnu", "cam", "secret")["status"] == 404
    with pytest.raises(rtsp.ProbeError):
        rtsp.describe("127.0.0.1", cam.port, "../etc", "cam", "secret")


def test_describe_injoignable():
    s = socket.socket(); s.bind(("127.0.0.1", 0)); p = s.getsockname()[1]; s.close()
    assert rtsp.describe("127.0.0.1", p, "stream1", "u", "p", timeout=1)["status"] == 0


def test_onvif_device_information():
    o = FakeOnvif()
    try:
        d = onvif.get_device_information("127.0.0.1", o.port, "cam", "secret")
        assert d == {"manufacturer": "tp-link", "model": "Tapo C520WS", "firmware": "1.2.3", "serial": "SN123"}
        assert onvif.get_device_information("127.0.0.1", o.port, "cam", "faux") is None
        assert o.calls == 2
    finally:
        o.close()


def test_onvif_echappe_les_caracteres_xml():
    o = FakeOnvif(user='a<b>&"c', pwd="x")
    try:
        assert onvif.get_device_information("127.0.0.1", o.port, 'a<b>&"c', "x")["model"] == "Tapo C520WS"
    finally:
        o.close()


def test_parse_probe_match():
    m = discovery.parse_probe_match(wsd_response("192.168.1.21", 2020))
    assert m["ip"] == "192.168.1.21" and m["onvif_port"] == 2020 and m["hint_model"] == "C520WS"
    assert discovery.parse_probe_match(b"pas du xml") is None
    # XML hostile (entité externe / explosion) : refusé sans exécution
    evil = b'<?xml version="1.0"?><!DOCTYPE x [<!ENTITY a SYSTEM "file:///etc/passwd">]><x>&a;</x>'
    assert discovery.parse_probe_match(evil) is None


def test_ws_discovery_unicast():
    w = FakeWsd(announce_ip="127.0.0.1")
    try:
        found = discovery.ws_discovery(["127.0.0.1"], timeout=1.5, target=w.addr)
        assert [f["ip"] for f in found] == ["127.0.0.1"] and found[0]["hint_model"] == "C520WS"
        assert b"NetworkVideoTransmitter" in w.received[0]
    finally:
        w.close()


def test_ws_discovery_ignore_une_ip_annoncee_differente_de_la_source():
    w = FakeWsd(announce_ip="192.168.1.99")  # la réponse vient de 127.0.0.1 mais annonce une autre machine
    try:
        assert discovery.ws_discovery(["127.0.0.1"], timeout=1.0, target=w.addr) == []
    finally:
        w.close()


def test_validate_subnets():
    ok = discovery.validate_subnets(["192.168.1.0/24"], ["192.168.1.0/24"])
    assert str(ok[0]) == "192.168.1.0/24"
    for bad in (["8.8.8.0/24"], ["192.168.2.0/24"], ["10.0.0.0/8"], ["192.168.1.0/24", "192.168.0.0/16"], [], ["pas-un-cidr"], ["0.0.0.0/0"]):
        with pytest.raises(discovery.ScanRefused):
            discovery.validate_subnets(bad, ["192.168.1.0/24"])
    big = discovery.validate_subnets(["10.1.0.0/20"], ["10.0.0.0/8"])
    assert big[0].num_addresses == 4096
    with pytest.raises(discovery.ScanRefused):
        discovery.validate_subnets(["10.1.0.0/19"], ["10.0.0.0/8"])


def test_port_scan_local(cam):
    # balaye uniquement 127.0.0.1 /32 sur le port du faux RTSP et un port fermé
    import ipaddress
    s = socket.socket(); s.bind(("127.0.0.1", 0)); closed = s.getsockname()[1]; s.close()
    res = discovery.port_scan([ipaddress.ip_network("127.0.0.1/32")], ports=(cam.port, closed), timeout=0.5)
    assert res == {"127.0.0.1": [cam.port]}


def test_arp_et_fusion(tmp_path):
    arp = tmp_path / "arp"
    arp.write_text("IP address       HW type     Flags       HW address            Mask     Device\n"
                   "192.168.1.21     0x1         0x2         AA:BB:CC:00:11:22     *        eth0\n"
                   "192.168.1.30     0x1         0x0         00:00:00:00:00:00     *        eth0\n")
    macs = discovery.read_arp(str(arp))
    assert macs == {"192.168.1.21": "aa:bb:cc:00:11:22"}
    wsd = [{"ip": "192.168.1.21", "onvif_port": 2020, "hint_model": "C520WS", "hint_name": "Tapo", "urn": ""}]
    ports = {"192.168.1.21": [554, 2020], "192.168.1.40": [554]}
    out = discovery.merge(wsd, ports, macs)
    assert [o["ip"] for o in out] == ["192.168.1.21", "192.168.1.40"]
    assert out[0]["mac"] == "aa:bb:cc:00:11:22" and out[0]["rtsp"] and out[0]["onvif"] and out[0]["hint_model"] == "C520WS"
    assert out[1]["onvif"] is False and out[1]["mac"] is None
