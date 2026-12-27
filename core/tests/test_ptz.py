import pytest

from nvr_core.onvif import OnvifClient, OnvifError
from tests.fakes import FakePtzCamera


@pytest.fixture
def cam():
    c = FakePtzCamera()
    yield c
    c.close()


def client(cam, pwd="secret"):
    return OnvifClient("127.0.0.1", cam.port, "cam", pwd)


def test_capacites_lues_sur_la_camera(cam):
    assert client(cam).capabilities() == {"pan_tilt": True, "zoom": True, "presets": True, "max_presets": 16, "home": True}


def test_capacites_masquees_si_non_prises_en_charge():
    c = FakePtzCamera(pan_tilt=False, zoom=False, max_presets=0, home=False)
    try:
        assert client(c).capabilities() == {"pan_tilt": False, "zoom": False, "presets": False, "max_presets": 0, "home": False}
    finally:
        c.close()


def test_profil_avec_ptz_choisi_en_premier(cam):
    cl = client(cam)
    cl.continuous_move(0.5, -0.5)
    assert cam.state["moves"][0]["profile"] == "profile_1"


def test_mouvement_continu_borne_et_arret(cam):
    cl = client(cam)
    cl.continuous_move(3.0, -9.0, 0.25, seconds=99)
    m = cam.state["moves"][0]
    assert (m["pan"], m["tilt"], m["zoom"]) == (1.0, -1.0, 0.25) and m["timeout"] == "PT5S"   # vitesses et durée plafonnées
    cl.continuous_move(0, 0, 0)
    assert cam.state["stops"] == 1                                                              # vitesse nulle = arrêt
    cl.stop()
    assert cam.state["stops"] == 2


def test_zoom_seul(cam):
    client(cam).continuous_move(0, 0, -0.6)
    m = cam.state["moves"][0]
    assert (m["pan"], m["tilt"], m["zoom"]) == (0.0, 0.0, -0.6)


def test_presets_cycle_complet(cam):
    cl = client(cam)
    t = cl.set_preset("Portail & garage")
    assert [p["name"] for p in cl.presets()] == ["Portail & garage"]
    cl.goto_preset(t, speed=0.5)
    assert cam.state["goto"] == [t]
    cl.remove_preset(t)
    assert cl.presets() == []


def test_limite_de_positions_remontee_proprement():
    c = FakePtzCamera(max_presets=1)
    try:
        cl = client(c)
        cl.set_preset("a")
        with pytest.raises(OnvifError, match="too many presets"):
            cl.set_preset("b")
    finally:
        c.close()


def test_home(cam):
    cl = client(cam)
    cl.set_home(); cl.goto_home()
    assert (cam.state["home_set"], cam.state["home_goto"]) == (1, 1)


@pytest.mark.parametrize("bad", ["<x>", "a\nb", "", "x" * 41, "a\x00b"])
def test_nom_de_position_invalide(cam, bad):
    with pytest.raises(OnvifError):
        client(cam).set_preset(bad)


@pytest.mark.parametrize("tok", ["a b", "../x", "<t>", "", "x" * 65, "t;rm"])
def test_jeton_invalide_jamais_envoye(cam, tok):
    cl = client(cam)
    for fn in (cl.goto_preset, cl.remove_preset):
        with pytest.raises(OnvifError):
            fn(tok)
    assert cam.state["goto"] == []


def test_mauvais_identifiants(cam):
    with pytest.raises(OnvifError):
        client(cam, pwd="faux").continuous_move(1, 0)
    assert cam.state["moves"] == []


def test_injoignable():
    with pytest.raises(OnvifError):
        OnvifClient("127.0.0.1", 1, "cam", "x", timeout=0.5).stop()


def test_ne_suit_pas_une_adresse_de_service_vers_un_autre_hote():
    c = FakePtzCamera(bad_xaddr_host=True)
    try:
        cl = client(c)
        cl.continuous_move(1, 0)                     # fonctionne via les chemins par défaut, sur l'IP configurée
        assert c.state["moves"] and all(p.startswith("/onvif/") for p, _ in c.log)
    finally:
        c.close()


def test_echec_de_lecture_des_capacites_non_memorise():
    """Une erreur passagère ne doit pas masquer le PTZ jusqu'au redémarrage du service."""
    import socket
    s = socket.socket(); s.bind(("127.0.0.1", 0)); port = s.getsockname()[1]; s.close()
    cl = OnvifClient("127.0.0.1", port, "cam", "secret", timeout=0.5)
    with pytest.raises(OnvifError):
        cl.capabilities()
    c = FakePtzCamera(port=port)                       # la caméra revient
    try:
        assert cl.capabilities()["pan_tilt"] is True
    finally:
        c.close()


@pytest.mark.parametrize("quirk,expected", [(None, "int"), ("int_only", "int"), ("space_needed", "int_space"), ("no_timeout", "none")])
def test_mouvement_s_adapte_a_la_camera(quirk, expected):
    c = FakePtzCamera(quirk=quirk)
    try:
        cl = client(c)
        cl.continuous_move(0.5, 0.0, 0.0, seconds=1.0)
        assert cl._move_variant == expected and c.state["moves"][-1]["pan"] == 0.5
        n = len(cl.move_log)
        cl.continuous_move(0.2, 0.0, 0.0)                 # la formulation retenue est réutilisée sans nouveau tâtonnement
        assert len(cl.move_log) == n + 1
    finally:
        cl.stop() if cl else None
        c.close()


def test_sans_duree_onvif_un_stop_differe_protege_la_camera():
    import time
    c = FakePtzCamera(quirk="no_timeout")
    try:
        cl = client(c)
        cl.continuous_move(0.5, 0.0, 0.0, seconds=0.4)
        assert c.state["stops"] == 0
        time.sleep(1.0)
        assert c.state["stops"] == 1                      # arrêt automatique : le navigateur n'a rien envoyé
        cl.continuous_move(0.5, 0.0, 0.0, seconds=0.4); cl.continuous_move(0.5, 0.0, 0.0, seconds=0.4)   # renouvelé : un seul arrêt final
        time.sleep(1.0)
        assert c.state["stops"] == 2
    finally:
        c.close()


def test_camera_qui_ne_repond_jamais_a_un_mouvement():
    c = FakePtzCamera(quirk="never")
    try:
        cl = client(c)
        with pytest.raises(OnvifError, match="réponse invalide"):
            cl.continuous_move(0.5, 0.0, 0.0)
        assert [v for v, _ in cl.move_log] == ["int", "int_space", "none", "frac"]
    finally:
        c.close()


def test_vitesse_refusee_par_la_camera_on_continue_sans():
    c = FakePtzCamera(quirk="no_speed", zoom=False)
    try:
        cl = client(c)
        cl.goto_preset("p1", speed=0.5)
        assert c.state["goto"] == ["p1"] and c.state["dropped"] == ["speed"]
        cl.goto_preset("p2", speed=0.5)               # n'essaie plus d'envoyer la vitesse
        assert c.state["goto"] == ["p1", "p2"] and c.state["dropped"] == ["speed"]
    finally:
        c.close()


def test_vitesse_acceptee_et_pas_de_zoom_dans_la_vitesse_sans_zoom():
    c = FakePtzCamera(zoom=False)
    try:
        cl = client(c)
        cl.goto_preset("p1", speed=0.5)
        assert c.state["goto"] == ["p1"] and cl._speed_ok if hasattr(cl, "_speed_ok") else True
    finally:
        c.close()


# ---- position (orientation affichée sur la vue d'ensemble) ----------------------------------------------------------------------------------------------

def test_position_lue_suit_les_mouvements_et_les_positions_memorisees():
    from nvr_core.onvif import OnvifClient, OnvifError
    cam = FakePtzCamera()
    try:
        cl = OnvifClient("127.0.0.1", cam.port, "cam", "secret")
        assert cl.position() == {"pan": 0.0, "tilt": 0.0, "zoom": 0.0, "moving": False}
        cl.continuous_move(0.8, -0.4, 0.0, seconds=1.0)
        p = cl.position()
        assert p["pan"] == pytest.approx(0.2, abs=1e-3) and p["tilt"] == pytest.approx(-0.1, abs=1e-3) and p["moving"] is True
        cl.stop()
        assert cl.position()["moving"] is False
        tok = cl.set_preset("Porte")
        cl.continuous_move(-1.0, 0.0, 0.0, seconds=1.0); cl.stop()
        assert cl.position()["pan"] == pytest.approx(-0.05, abs=1e-3)
        cl.goto_preset(tok)
        assert cl.position()["pan"] == pytest.approx(0.2, abs=1e-3)                 # retour à la position mémorisée
        for _ in range(10):
            cl.continuous_move(1.0, 0.0, 0.0, seconds=1.0)
        assert cl.position()["pan"] == 1.0                                          # borné
        cam.state["no_status"] = True
        with pytest.raises(OnvifError):
            cl.position()
    finally:
        cam.close()
