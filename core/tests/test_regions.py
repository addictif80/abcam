"""Zones et masques en FORMES LIBRES : validation, conversion des anciens rectangles, remplissage exact, masques qui couvrent toujours un peu plus que leur forme,
et même résultat dans la détection de mouvement, l'analyse par IA et la reconnaissance de visages."""
import time

import numpy as np
import pytest

from nvr_core import regions as R
from nvr_core.ai import blank_mask
from nvr_core.motion import H, W, DetectCfg, build_mask, parse_detect

TRI = [[0.1, 0.1], [0.9, 0.1], [0.5, 0.9]]
L = [[0.1, 0.1], [0.5, 0.1], [0.5, 0.5], [0.9, 0.5], [0.9, 0.9], [0.1, 0.9]]


# ---- validation -----------------------------------------------------------------------------------------------------------------------------------------

@pytest.mark.parametrize("bad", [
    None, "x", 5, [], [[0, 0]], [[0, 0], [1, 1]], [[0, 0], [1, 1], [2, 0]], [[0, 0], [1, 1], [-0.1, 0]], [["a", 0], [1, 1], [0, 1]], [[0, 0, 0], [1, 1, 1], [0, 1, 1]],
    [[0, 0], [0, 0], [0, 0]], [[0.1, 0.1], [0.2, 0.1], [0.15, 0.1]],                          # points confondus ou alignés : aire nulle
    [[0.1, 0.1], [0.101, 0.1], [0.1, 0.101]],                                                    # trop petit pour être une forme
    [[0.1, 0.1]] * 3 + [[float("nan"), 0]] + [[0.5, 0.5]], [[True, 0], [1, 1], [0, 1]],
    [[0.1 * (i % 7) / 7, 0.1 * (i % 5) / 5] for i in range(33)],                                # plus de 32 points
    [2, 0, 1, 1], [0, 0, 0, 1], ["a", "b", "c", "d"], [0.1, 0.1], [float("inf"), 0, 1, 1],       # anciens rectangles invalides
])
def test_formes_invalides_refusees(bad):
    assert R.to_polygon(bad) is None


def test_polygone_valide_arrondi_et_referme():
    p = R.to_polygon([[0.12345678, 0.1], [0.9, 0.1], [0.9, 0.1], [0.5, 0.9], [0.12345678, 0.1]])      # point répété, forme déjà refermée
    assert p == [(0.1235, 0.1), (0.9, 0.1), (0.5, 0.9)]
    assert R.to_polygon([[0, 0], [1, 0], [1, 1], [0, 1]]) is not None                                # toute l'image : autorisé


def test_ancien_rectangle_converti_et_borne():
    assert R.to_polygon([0.1, 0.2, 0.5, 0.4]) == [(0.1, 0.2), (0.6, 0.2), (0.6, 0.6), (0.1, 0.6)]
    assert R.to_polygon([0.8, 0.8, 0.5, 0.5]) == [(0.8, 0.8), (1.0, 0.8), (1.0, 1.0), (0.8, 1.0)]   # débordement ramené dans l'image


def test_normalize_ignore_sans_erreur_et_plafonne():
    items = [TRI, "x", [2, 0, 1, 1], L, None, [0.1, 0.1, 0.3, 0.3]]
    out = R.normalize(items)
    assert len(out) == 3 and out[0][0] == (0.1, 0.1) and len(out[1]) == 6
    assert len(R.normalize([TRI] * 40)) == R.MAX_SHAPES and R.normalize(None) == [] and R.normalize("n'importe quoi") == []


def test_normalize_idempotent():
    once = R.normalize([TRI, L, [0.1, 0.1, 0.3, 0.3]])
    assert R.normalize(once) == once


# ---- remplissage ---------------------------------------------------------------------------------------------------------------------------------------

def test_rectangle_identique_a_l_ancien_comportement():
    x, y, w, h = 0.1, 0.2, 0.5, 0.4
    old = np.zeros((H, W), bool)
    old[int(y * H):max(int(y * H) + 1, int((y + h) * H + .999)), int(x * W):max(int(x * W) + 1, int((x + w) * W + .999))] = True
    assert (R.rasterize(R.normalize([[x, y, w, h]]), W, H) == old).all() and (R.rasterize(R.normalize([[x, y, w, h]]), W, H, cover=True) == old).all()


def test_triangle_et_forme_concave():
    t = R.rasterize(R.normalize([TRI]), 640, 360)
    assert abs(t.mean() - R.area(R.to_polygon(TRI))) < 0.004
    assert t[40, 320] and not t[40, 20] and t[300, 320] and not t[300, 100]                          # base large en haut, pointe en bas
    m = R.rasterize(R.normalize([L]), 100, 100)
    assert m[20, 20] and not m[20, 70] and m[70, 70] and m[70, 20]                                    # un « L » : le coin en haut à droite est dehors
    assert abs(m.mean() - R.area(R.to_polygon(L))) < 0.004


def test_masque_couvre_toujours_au_moins_la_forme():
    for shape in (TRI, L, [[0.13, 0.17], [0.61, 0.11], [0.77, 0.58], [0.31, 0.83]]):
        poly = R.normalize([shape])
        for w, h in ((160, 90), (640, 360), (97, 53)):
            center, cover = R.rasterize(poly, w, h), R.rasterize(poly, w, h, cover=True)
            assert (center & ~cover).sum() == 0 and cover.sum() >= center.sum()                       # « couvre » ⊇ « centre »
    thin = R.normalize([[[0.1, 0.5], [0.9, 0.5005], [0.9, 0.5155], [0.1, 0.514]]])                    # bande plus fine qu'un pixel
    assert R.rasterize(thin, 160, 90, cover=True).any()


def test_plusieurs_formes_union_et_lignes_de_bord():
    two = R.normalize([[[0.0, 0.0], [0.2, 0.0], [0.2, 0.2], [0.0, 0.2]], [[0.8, 0.8], [1.0, 0.8], [1.0, 1.0], [0.8, 1.0]]])
    m = R.rasterize(two, 100, 100)
    assert m[5, 5] and m[95, 95] and not m[50, 50] and m[0, 0] and m[99, 99]


def test_rapide_meme_au_pire_cas():
    rng = np.random.default_rng(3)
    polys = []
    while len(polys) < 16:
        a = np.sort(rng.uniform(0, 2 * np.pi, 32))
        p = R.to_polygon([[0.5 + 0.45 * np.cos(t) * rng.uniform(.4, 1), 0.5 + 0.45 * np.sin(t) * rng.uniform(.4, 1)] for t in a])        # 16 formes de 32 points
        if p:
            polys.append(p)
    t0 = time.perf_counter()
    R.rasterize(polys, 1920, 1080, cover=True)
    assert time.perf_counter() - t0 < 2.0


# ---- consommateurs : un seul sens de « dedans » -------------------------------------------------------------------------------------------------------

def test_detection_de_mouvement_zone_en_triangle_et_masque_libre():
    cfg = parse_detect({"enabled": True, "sensitivity": 5, "zones": [TRI], "masks": [[[0.4, 0.1], [0.6, 0.1], [0.6, 0.3], [0.4, 0.3]]]})
    assert cfg.zones[0][0] == (0.1, 0.1) and len(cfg.masks) == 1
    m = build_mask(cfg)
    assert m.shape == (H, W) and m[int(.2 * H), int(.2 * W)] and not m[int(.8 * H), int(.1 * W)]       # dans le triangle / hors du triangle
    assert not m[int(.2 * H), int(.5 * W)]                                                              # dans le triangle MAIS sous le masque
    assert build_mask(DetectCfg(zones=[[0, 0, 1, 1]], masks=[[0, 0, 1, 1]])).sum() == 0                # anciens rectangles : toujours acceptés
    assert build_mask(DetectCfg()).all()                                                                # rien : toute l'image


def test_ia_et_visages_meme_definition():
    keep = blank_mask(640, 360, [TRI], [[[0.4, 0.1], [0.6, 0.1], [0.6, 0.3], [0.4, 0.3]]])
    assert keep.shape == (360, 640) and keep[int(.2 * 360), int(.2 * 640)] and not keep[int(.8 * 360), int(.1 * 640)] and not keep[int(.2 * 360), int(.5 * 640)]
    assert blank_mask(64, 36, [], [[0.0, 0.0, 1.0, 1.0]]).sum() == 0 and blank_mask(64, 36, [], []).all()
    allowed = blank_mask(640, 360, ["x", [2, 0, 1, 1]], [])                                             # zones toutes invalides : comme « aucune zone », jamais « rien analysé par erreur »
    assert allowed.all()


# ---- de bout en bout dans l'analyseur de mouvement : le mouvement hors de la forme est ignoré, dans la forme il déclenche ----------------------------------

def _still(rng):
    base = np.full((H, W), 110, np.float32) + np.linspace(0, 20, W)[None, :]
    return np.clip(base + rng.normal(0, 2.0, (H, W)), 0, 255).astype(np.uint8)


def _events(cfg, bx, by):
    from nvr_core.motion import Analyzer
    rng = np.random.default_rng(11)
    a = Analyzer(cfg)
    out = []
    frames = [_still(rng) for _ in range(20)]
    for i in range(10):                                                                           # un bloc 14×14 qui bouge sur place
        f = _still(rng)
        f[by:by + 14, bx + (i % 2) * 6:bx + (i % 2) * 6 + 14] = 240
        frames.append(f)
    frames += [_still(rng) for _ in range(50)]
    for i, f in enumerate(frames):
        out += [d.kind for d in a.feed(f, 1000.0 + i / 4)]
    return out


def test_mouvement_dans_la_forme_declenche_hors_de_la_forme_non():
    tri = [[0.0, 0.0], [1.0, 0.0], [0.0, 1.0]]                                                   # triangle : moitié haut-gauche de l'image
    cfg = DetectCfg(enabled=True, sensitivity=8, zones=[tri])
    assert _events(cfg, 10, 10) == ["start", "end"]                                              # dans le triangle
    assert _events(cfg, 130, 70) == []                                                           # de l'autre côté de la diagonale
    cfgm = DetectCfg(enabled=True, sensitivity=8, masks=[tri])                                   # même forme, en masque : le contraire
    assert _events(cfgm, 10, 10) == [] and _events(cfgm, 130, 70) == ["start", "end"]
