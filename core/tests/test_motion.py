import numpy as np
import pytest

from nvr_core.motion import H, W, Analyzer, DetectCfg, build_mask, confidence, parse_detect

rng = np.random.default_rng(7)


def still(noise=2.0):
    base = np.full((H, W), 110, np.float32) + np.linspace(0, 20, W)[None, :]
    return np.clip(base + rng.normal(0, noise, (H, W)), 0, 255).astype(np.uint8)


def with_box(frame, x, y, w, h, val=240):
    f = frame.copy()
    f[y:y + h, x:x + w] = val
    return f


def run(an, frames, fps=4, t0=1000.0):
    ev = []
    for i, f in enumerate(frames):
        ev += [(round(d.at - t0, 2), d.kind, d) for d in an.feed(f, t0 + i / fps)]
    return ev


def an(**kw):
    return Analyzer(DetectCfg(enabled=True, **kw))


def test_scene_fixe_avec_bruit_ne_declenche_rien():
    a = an()
    assert run(a, [still() for _ in range(200)]) == []


def test_objet_qui_passe_demarre_puis_termine_apres_le_calme():
    a = an()
    frames = [still() for _ in range(20)]
    for i in range(12):                                               # 3 s de mouvement : un bloc 20×20 qui se déplace
        frames.append(with_box(still(), 10 + i * 10, 30, 20, 20))
    frames += [still() for _ in range(60)]                            # 15 s de calme
    ev = run(a, frames)
    kinds = [k for _, k, _ in ev]
    assert kinds == ["start", "end"], kinds
    start, end = ev[0], ev[1]
    assert 5.0 <= start[0] <= 6.0                                      # début ≈ à l'arrivée de l'objet (5 s)
    assert end[0] < 9.0 and end[2].at - 1000 >= start[0]               # la fin est datée au DERNIER mouvement, pas à la fin du délai de calme
    bbox = start[2].bbox
    assert bbox is not None and bbox[2] > 0.05 and 0.2 < bbox[1] < 0.5 # cadre sur l'objet (zone 20×20 sur 160×90)


def test_un_objet_immobile_finit_par_etre_absorbe_et_l_evenement_se_ferme():
    a = an()
    frames = [still() for _ in range(20)] + [with_box(still(), 60, 30, 30, 30) for _ in range(400)]
    kinds = [k for _, k, _ in run(a, frames)]
    assert kinds == ["start", "end"]


def test_changement_global_de_lumiere_ignore():
    a = an()
    frames = [still() for _ in range(20)] + [np.clip(still().astype(int) + 70, 0, 255).astype(np.uint8) for _ in range(40)] + [still() for _ in range(40)]
    assert [k for _, k, _ in run(a, frames)] == []


def test_zone_active_et_masque_de_vie_privee():
    zone = [[0.5, 0.0, 0.5, 1.0]]                                      # moitié droite seulement
    a = an(zones=zone)
    left = [still() for _ in range(20)] + [with_box(still(), 10, 30, 30, 30) for _ in range(8)] + [still() for _ in range(40)]
    assert run(a, left) == []                                          # mouvement hors zone : ignoré
    b = an(zones=zone)
    right = [still() for _ in range(20)] + [with_box(still(), 110, 30, 30, 30) for _ in range(8)] + [still() for _ in range(60)]
    assert [k for _, k, _ in run(b, right)] == ["start", "end"]
    c = an(masks=[[0.6, 0.2, 0.3, 0.5]])                               # voisin / voie publique masqués
    masked = [still() for _ in range(20)] + [with_box(still(), 100, 25, 30, 30) for _ in range(8)] + [still() for _ in range(60)]
    assert run(c, masked) == []


def test_sensibilite():
    small = lambda: [still() for _ in range(20)] + [with_box(still(), 70, 40, 9, 9) for _ in range(10)] + [still() for _ in range(60)]
    assert [k for _, k, _ in run(an(sensitivity=10), small())] == ["start", "end"]       # petit objet : vu à 10
    assert run(an(sensitivity=1), small()) == []                                         # … ignoré à 1


def test_nouveau_mouvement_dans_le_delai_prolonge_le_meme_evenement():
    a = an(quiet_s=6, gap_s=10)
    frames = [still() for _ in range(20)] + [with_box(still(), 40, 30, 25, 25) for _ in range(6)] + [still() for _ in range(12)] + [with_box(still(), 100, 30, 25, 25) for _ in range(6)] + [still() for _ in range(80)]
    kinds = [k for _, k, _ in run(a, frames)]
    assert kinds == ["start", "end"]                                   # 3 s de calme < 6 s : un seul événement


def test_pas_de_cadre_quand_le_mouvement_est_eparpille_ou_enorme():
    a = an()
    f = [still() for _ in range(20)]
    noisy = still()
    for _ in range(200):
        noisy[rng.integers(0, H), rng.integers(0, W)] = 255             # mouvement éparpillé : points isolés
    f += [noisy.copy() for _ in range(6)] + [still() for _ in range(40)]
    ev = run(a, f)
    assert all(d.bbox is None for _, k, d in ev if k == "start")


def test_reinitialisation_apres_mouvement_de_camera():
    a = an()
    run(a, [still() for _ in range(20)])
    a.reset()
    shifted = np.clip(still().astype(int) + 30, 0, 255).astype(np.uint8)
    assert run(a, [with_box(shifted, 50, 30, 30, 30) for _ in range(3)] + [shifted for _ in range(5)]) == []   # nouveau fond : rien pendant la mise en route


def test_config_invalide_tolere_et_confiance_bornee():
    c = parse_detect({"enabled": True, "sensitivity": 99, "zones": [[2, 2, 1, 1], "x", [0.1, 0.1, 0.5, 0.5]], "masks": None, "quiet_s": "abc" if False else 1})
    assert c.sensitivity == 10 and c.zones == [[(0.1, 0.1), (0.6, 0.1), (0.6, 0.6), (0.1, 0.6)]] and c.quiet_s == 2.0 and parse_detect(None).enabled is False      # l'ancien rectangle devient une forme à quatre points
    assert 30 <= confidence(0.0001, c) <= 95 and confidence(1.0, c) == 95
    assert build_mask(DetectCfg(zones=[[0, 0, 1, 1]], masks=[[0, 0, 1, 1]])).sum() == 0


def test_cadre_sur_un_objet_rapide_malgre_le_fantome_de_l_ancienne_position():
    """La différence d'images montre l'objet à deux endroits ; l'ancien cadre (tout le masque) était rejeté. Le nouveau prend la zone connexe principale."""
    a = an()
    frames = [still() for _ in range(20)]
    for i in range(10):
        frames.append(with_box(still(), 10 + (i % 2) * 70, 30, 24, 24))      # saute de 70 px : deux taches éloignées dans la différence
    frames += [still() for _ in range(60)]
    ev = [d for _, k, d in run(a, frames) if k == "start"]
    assert ev and ev[0].bbox is not None
    x, y, w, h = ev[0].bbox
    assert 0.10 < w < 0.30 and 0.15 < h < 0.40 and 0 <= x < 0.9            # un seul objet (≈ 24 px sur 160), pas les deux taches réunies


def test_cadre_reunit_les_zones_voisines_d_un_meme_objet():
    from nvr_core.motion import _components
    import numpy as np
    m = np.zeros((45, 80), bool)
    m[10:14, 10:14] = True
    m[10:14, 16:20] = True                                                    # 2 blocs d'écart : même objet
    assert len(_components(m)) == 2
    a = an()
    bb = a._bbox(m)
    assert bb is not None and bb[2] == pytest.approx(10 / 80, abs=0.01)
    m2 = m.copy(); m2[30:34, 60:64] = True                                    # autre objet très loin : ignoré
    bb2 = a._bbox(m2)
    assert bb2 is not None and bb2[0] < 0.2


# ---- cadre DANS l'image d'événement (l'objet a bougé entre la détection et la prise de l'image) -----------------------------------------------------

def _jpeg(frame90, w=640, h=360):
    """Encode une image 160×90 en JPEG w×h (comme le ferait go2rtc pour l'image pleine résolution)."""
    import subprocess
    return subprocess.run(["ffmpeg", "-hide_banner", "-loglevel", "error", "-f", "rawvideo", "-pix_fmt", "gray", "-s", f"{W}x{H}", "-i", "pipe:0", "-vf", f"scale={w}:{h}", "-frames:v", "1", "-f", "image2pipe", "-vcodec", "mjpeg", "pipe:1"],
                          input=frame90.tobytes(), capture_output=True, check=True).stdout


def _thread(frames):
    from types import SimpleNamespace
    from nvr_core.detector import MotionThread
    t = MotionThread(SimpleNamespace(ffmpeg="ffmpeg", rtsp_port=0, clock=lambda: 0.0, last_ptz={}, events=None), 1, DetectCfg(enabled=True))
    for f in frames:
        t.bg.append(f)
    return t


def test_localise_l_objet_a_sa_place_actuelle_pas_a_celle_de_la_detection():
    t = _thread([still() for _ in range(12)])
    img = _jpeg(with_box(still(), 100, 40, 24, 24))                        # l'objet est maintenant à droite (x ≈ 100/160)
    bb = t.locate(img)
    assert bb is not None
    assert 0.55 < bb[0] < 0.70 and 0.35 < bb[1] < 0.50 and 0.10 < bb[2] < 0.25 and 0.18 < bb[3] < 0.38


def test_localisation_impossible_sans_fond_assez_long_ou_objet_immobile_ou_changement_global():
    assert _thread([still() for _ in range(3)]).locate(_jpeg(with_box(still(), 40, 30, 24, 24))) is None       # pas assez d'images de fond
    boxed = with_box(still(), 40, 30, 24, 24)
    assert _thread([boxed.copy() for _ in range(12)]).locate(_jpeg(boxed)) is None                              # immobile depuis des secondes : rien ne diffère du fond
    bright = np.full((H, W), 220, np.uint8)
    assert _thread([still() for _ in range(12)]).locate(_jpeg(bright)) is None                                  # lumière allumée : changement global
    assert _thread([still() for _ in range(12)]).locate(b"pas une image") is None


def test_localisation_ecarte_le_fantome_d_un_objet_qui_etait_immobile_puis_parti():
    """Un objet immobile longtemps (dans le fond) puis en mouvement : l'image diffère du fond à son ancienne place ET à la nouvelle ; le cadre doit être à la nouvelle."""
    f = [with_box(still(), 10, 30, 24, 24) for _ in range(10)] + [with_box(still(), 60, 30, 24, 24), with_box(still(), 90, 30, 24, 24)]
    t = _thread(f)
    bb = t.locate(_jpeg(with_box(still(), 112, 30, 24, 24)))               # il est maintenant en x ≈ 112
    assert bb is not None and bb[0] > 0.55, bb                             # pas à l'ancienne place (x ≈ 10/160 = 0,06)
    # objet arrêté (plus de mouvement récent) : on garde ce qui diffère du fond, sans prétendre savoir
    g = [with_box(still(), 10, 30, 24, 24) for _ in range(12)]
    assert _thread(g).locate(_jpeg(with_box(still(), 112, 30, 24, 24))) is not None
