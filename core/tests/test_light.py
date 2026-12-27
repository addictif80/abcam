"""Lumière et sirène : sonde des capacités, commandes, extinction automatique, erreurs courtes — contre une fausse caméra Tapo (aucune vraie caméra ici)."""
import json
import threading
import time

import pytest

from nvr_core import light as lm
from nvr_core.light import LightError, LightService

CAM = {"ip": "192.168.1.21", "username": "cam", "password": "secret-cam", "light": {"enabled": True}}


class FakeTapo:
    """Imite l'API de pytapo ; `caps` choisit ce que la « caméra » sait faire."""
    log: list = []

    def __init__(self, caps="whitelamp+siren", fail=None, slow=0.0):
        self.caps, self.fail, self.slow, self.white = caps, fail, slow, False

    def _chk(self, name):
        if self.slow:
            time.sleep(self.slow)
        if self.fail:
            raise Exception(self.fail)
        FakeTapo.log.append(name)

    def getForceWhitelampState(self):
        self._chk("getForceWhitelampState")
        return self.white if "whitelamp" in self.caps else None

    def setForceWhitelampState(self, on):
        self._chk(("setForceWhitelampState", on)); self.white = on

    def getFloodlightCapability(self):
        self._chk("getFloodlightCapability")
        if "floodlight" not in self.caps:
            raise Exception("Method not supported (-40106)")
        return {"x": 1}

    def manualFloodlightOp(self, on):
        self._chk(("manualFloodlightOp", on))

    def getNightlightStatus(self):
        self._chk("getNightlightStatus")
        if "nightlight" not in self.caps:
            raise Exception("method not found")
        return {}

    def manualNightlightOp(self, on):
        self._chk(("manualNightlightOp", on))

    def getAlarmConfig(self):
        self._chk("getAlarmConfig")
        if "siren" not in self.caps:
            return [{"result": {"alarm_mode": ["light"]}}]
        return [{"result": {"alarm_mode": ["sound", "light"], "enabled": "on"}}]

    def startManualAlarm(self):
        self._chk("startManualAlarm")

    def stopManualAlarm(self):
        self._chk("stopManualAlarm")


@pytest.fixture(autouse=True)
def clear():
    FakeTapo.log = []


def svc(**kw):
    t = FakeTapo(**kw)
    return LightService(factory=lambda ip, u, p: t), t


def test_sonde_lumiere_blanche_et_sirene():
    s, t = svc()
    r = s.info(1, CAM)
    assert r == {"available": True, "light": "whitelamp", "siren": True, "on": False, "error": None}


@pytest.mark.parametrize("caps,light,siren", [("floodlight", "floodlight", False), ("nightlight+siren", "nightlight", True), ("siren", None, True), ("", None, False)])
def test_sonde_selon_le_modele(caps, light, siren):
    s, _ = svc(caps=caps)
    r = s.info(1, CAM)
    assert (r["light"], r["siren"], r["available"]) == (light, siren, bool(light or siren))


def test_sonde_en_cache_et_etat_relu():
    s, t = svc()
    s.info(1, CAM)
    n = FakeTapo.log.count("getAlarmConfig")
    t.white = True
    r = s.info(1, CAM)
    assert r["on"] is True and FakeTapo.log.count("getAlarmConfig") == n            # capacités en cache, état relu


@pytest.mark.parametrize("msg,code", [("Invalid authentication data", "auth"), ("Max retries exceeded: connection refused", "network"), ("Method not supported", None), ("boum", None)])
def test_erreurs_traduites_en_codes_courts(msg, code):
    s, _ = svc(fail=msg)
    r = s.info(1, CAM)
    assert r["available"] is False and r["error"] == code and "secret" not in json.dumps(r)


def test_delai_strict(monkeypatch):
    monkeypatch.setattr(lm, "CALL_TIMEOUT", 0.3)
    s, _ = svc(slow=2)
    t0 = time.monotonic()
    r = s.info(1, CAM)
    assert time.monotonic() - t0 < 3 and r["error"] == "timeout"


def test_allumer_eteindre_et_extinction_automatique(monkeypatch):
    s, t = svc()
    r = s.set_light(1, CAM, True, 5)
    assert r == {"on": True, "off_in": 5} and t.white is True and ("setForceWhitelampState", True) in FakeTapo.log
    s._cancel(1, "light"); s._arm(1, CAM, "light", 0.2)                        # raccourci : la minuterie réelle est testée ci-dessous
    time.sleep(1.2)
    assert t.white is False                                                    # éteinte toute seule
    s.set_light(1, CAM, True, None)
    assert s.set_light(1, CAM, False, None) == {"on": False, "off_in": 0} and t.white is False and (1, "light") not in s.timers


def test_duree_bornee():
    s, _ = svc()
    assert s.set_light(1, CAM, True, 10**6)["off_in"] == lm.LIGHT_MAX_S
    assert s.set_light(1, CAM, True, 1)["off_in"] == 5
    assert s.set_light(1, CAM, True, None)["off_in"] == lm.LIGHT_DEFAULT_S
    assert s.siren(1, CAM, True, 10**6)["off_in"] == lm.SIREN_MAX_S
    assert s.siren(1, CAM, True, None)["off_in"] == lm.SIREN_DEFAULT_S
    s.shutdown()


def test_commande_refusee_si_la_camera_ne_sait_pas():
    s, _ = svc(caps="siren")
    with pytest.raises(LightError) as e:
        s.set_light(1, CAM, True, 10)
    assert e.value.code == "unsupported"
    s2, _ = svc(caps="whitelamp")
    with pytest.raises(LightError) as e:
        s2.siren(1, CAM, True, 10)
    assert e.value.code == "unsupported"
    assert not any(isinstance(x, tuple) and x[0].startswith("set") for x in FakeTapo.log)


def test_floodlight_et_nightlight():
    s, _ = svc(caps="floodlight")
    s.set_light(1, CAM, True, 10)
    assert ("manualFloodlightOp", True) in FakeTapo.log
    s.shutdown()
    s2, _ = svc(caps="nightlight")
    s2.set_light(2, CAM, True, 10)
    assert ("manualNightlightOp", True) in FakeTapo.log
    s2.shutdown()


def test_sirene_demarre_et_s_arrete():
    s, _ = svc()
    s.siren(1, CAM, True, 5)
    s.siren(1, CAM, False, None)
    assert "startManualAlarm" in FakeTapo.log and "stopManualAlarm" in FakeTapo.log and (1, "siren") not in s.timers


def test_extinction_automatique_reessaie(monkeypatch):
    monkeypatch.setattr(lm, "RETRY_GAP", 0.01)
    s, t = svc()
    s.set_light(1, CAM, True, 30)
    s._cancel(1, "light")
    n = {"i": 0}
    real = t.setForceWhitelampState

    def flaky(on):
        n["i"] += 1
        if n["i"] < 3:
            raise Exception("connection refused")
        real(on)
    t.setForceWhitelampState = flaky
    s._arm(1, CAM, "light", 0.05)
    time.sleep(0.8)
    assert t.white is False and n["i"] == 3


# ---- API du service ----------------------------------------------------------------------------------------------------------------------------------

def service(tmp_path, monkeypatch, **kw):
    from nvr_core.api import Config, Service
    rt = tmp_path / "runtime.json"
    rt.write_text(json.dumps({"scan_subnets": ["192.168.1.0/24"]}))
    monkeypatch.setenv("NVR_RUNTIME_JSON", str(rt)); monkeypatch.setenv("NVR_STORAGE_ROOT", str(tmp_path))
    s = Service(Config())
    t = FakeTapo(**kw)
    s.light = LightService(factory=lambda ip, u, p: t)
    s.cams = {1: {"ip": "192.168.1.21", "username": "cam", "password": "secret-cam", "enabled": True, "light": {"enabled": True}}}
    return s, t


def test_api_info_et_commandes(tmp_path, monkeypatch):
    s, t = service(tmp_path, monkeypatch)
    code, r = s.dispatch("GET", "/light/1/info", {})
    assert code == 200 and r["light"] == "whitelamp" and r["siren"] is True and "secret" not in json.dumps(r)
    code, r = s.dispatch("POST", "/light/1/light", {"on": True, "seconds": 20})
    assert code == 200 and r == {"ok": True, "on": True, "off_in": 20} and t.white is True and 1 in s.last_ptz
    assert s.dispatch("POST", "/light/1/light", {"on": False})[0] == 200 and t.white is False
    assert s.dispatch("POST", "/light/1/siren", {"on": True, "seconds": 5})[0] == 200
    s.dispatch("POST", "/light/1/siren", {"on": False})
    for bad in ({}, {"on": "oui"}, {"on": 1}):
        assert s.dispatch("POST", "/light/1/light", bad)[0] == 400
    assert s.dispatch("POST", "/light/9/light", {"on": True})[0] == 404
    s.light.shutdown()


def test_api_erreurs_courtes(tmp_path, monkeypatch):
    s, _ = service(tmp_path, monkeypatch, caps="siren")
    code, r = s.dispatch("POST", "/light/1/light", {"on": True})
    assert code == 502 and r == {"ok": False, "code": "unsupported"}
    s2, _ = service(tmp_path, monkeypatch, fail="Invalid authentication data with password secret-cam")
    code, r = s2.dispatch("GET", "/light/1/info", {})
    assert code == 200 and r["available"] is False and r["error"] == "auth" and "secret-cam" not in json.dumps(r)


# ---- anti-blocage : les caméras Tapo suspendent l'accès local après quelques mauvais identifiants ----------------------------------------------------

class Clock:
    t = 1000.0

    def __call__(self):
        return self.t


def counting(**kw):
    t = FakeTapo(**kw)
    calls = {"n": 0}

    def factory(ip, u, p):
        calls["n"] += 1
        return t
    clk = Clock()
    return LightService(factory=factory, clock=clk), t, calls, clk


def test_desactive_par_defaut_aucun_echange_avec_la_camera():
    s, _, calls, _ = counting()
    for cam in ({"ip": "192.168.1.21", "username": "c", "password": "p"}, {**CAM, "light": {"enabled": False}}, {**CAM, "light": None}):
        r = s.info(1, cam)
        assert r["available"] is False and r["error"] == "disabled"
    with pytest.raises(LightError) as e:
        s.set_light(1, {"ip": "x", "username": "c", "password": "p"}, True, 10)
    assert e.value.code == "disabled" and calls["n"] == 0


def test_identifiants_refuses_une_seule_tentative_puis_une_heure_de_pause():
    s, _, calls, clk = counting(fail="Invalid authentication data")
    s.info(1, CAM)
    n = calls["n"]
    assert n == 1                                                           # une seule connexion, pas une par sonde
    for _ in range(20):                                                     # 20 ouvertures du plein écran en 30 minutes : aucune nouvelle tentative
        clk.t += 90
        assert s.info(1, CAM)["error"] == "auth"
    assert calls["n"] == n
    clk.t += 3600
    s.info(1, CAM)
    assert calls["n"] == n + 1                                              # au bout d'une heure seulement


def test_suspension_annoncee_par_la_camera_pause_de_30_minutes_et_commandes_refusees_sans_tentative():
    s, _, calls, clk = counting(fail="Temporary Suspension: Try again in 1727 seconds")
    r = s.info(1, CAM)
    assert r["error"] == "locked" and calls["n"] == 1
    with pytest.raises(LightError) as e:
        s.set_light(1, CAM, True, 10)
    assert e.value.code == "locked" and calls["n"] == 1                     # la commande n'a pas réessayé
    clk.t += 1700
    s.info(1, CAM)
    assert calls["n"] == 1
    clk.t += 200
    s.info(1, CAM)
    assert calls["n"] == 2


def test_une_seule_authentification_par_sonde_reussie():
    s, _, calls, _ = counting()
    s.info(1, CAM)
    assert calls["n"] == 1


def test_bibliotheque_appelee_sans_nouvelle_tentative_automatique():
    import inspect
    assert "retryStok=False" in inspect.getsource(lm.default_factory)
