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
    assert c.sensitivity == 10 and c.zones == [[0.1, 0.1, 0.5, 0.5]] and c.quiet_s == 2.0 and parse_detect(None).enabled is False
    assert 30 <= confidence(0.0001, c) <= 95 and confidence(1.0, c) == 95
    assert build_mask(DetectCfg(zones=[[0, 0, 1, 1]], masks=[[0, 0, 1, 1]])).sum() == 0
