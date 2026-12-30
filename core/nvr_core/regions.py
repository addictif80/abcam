"""Zones surveillées et masques de confidentialité : FORMES LIBRES (polygones).

Une forme est une suite de 3 à 32 points [x, y] normalisés (0 à 1, origine en haut à gauche) reliés dans l'ordre, le dernier revenant au premier.
Les anciens rectangles [x, y, largeur, hauteur] (quatre nombres) restent acceptés partout et sont convertis en polygones à quatre points : rien à migrer.

Même fonction pour tout le monde (détection de mouvement, analyse par IA, reconnaissance de visages) : une seule définition de « ce qui est dedans ».
Remplissage « pair-impair » : une forme qui se recoupe a un trou là où elle se croise. Pur numpy (aucun OpenCV : la détection de mouvement n'en dépend pas).
"""
from __future__ import annotations

import math

import numpy as np

MAX_SHAPES = 16          # formes par liste (zones, masques)
MIN_POINTS = 3
MAX_POINTS = 32
MIN_AREA = 0.0004        # 0,04 % de l'image : en dessous, ce n'est pas une forme mais un trait

Polygon = list[tuple[float, float]]


def _num(v) -> float | None:
    if isinstance(v, bool) or not isinstance(v, (int, float)) or not math.isfinite(v):
        return None
    return float(v)


def area(pts: Polygon) -> float:
    """Aire (formule des lacets), en fraction de l'image."""
    s = 0.0
    for i, (x1, y1) in enumerate(pts):
        x2, y2 = pts[(i + 1) % len(pts)]
        s += x1 * y2 - x2 * y1
    return abs(s) / 2


def to_polygon(item) -> Polygon | None:
    """Une forme valide, arrondie à 4 décimales, ou None. Accepte un polygone [[x, y], …] ou un ancien rectangle [x, y, l, h]."""
    if not isinstance(item, (list, tuple)):
        return None
    if len(item) == 4 and all(_num(v) is not None for v in item):                      # ancien rectangle
        x, y, w, h = (float(v) for v in item)
        if not (0 <= x < 1 and 0 <= y < 1 and 0 < w <= 1 and 0 < h <= 1):
            return None
        w, h = min(w, 1 - x), min(h, 1 - y)
        pts = [(x, y), (x + w, y), (x + w, y + h), (x, y + h)]
    else:
        if not MIN_POINTS <= len(item) <= MAX_POINTS:
            return None
        pts = []
        for p in item:
            if not isinstance(p, (list, tuple)) or len(p) != 2:
                return None
            a, b = _num(p[0]), _num(p[1])
            if a is None or b is None or not (0 <= a <= 1 and 0 <= b <= 1):
                return None
            if not pts or (a, b) != pts[-1]:                                            # deux points identiques de suite ne comptent qu'une fois
                pts.append((a, b))
        if len(pts) > 1 and pts[0] == pts[-1]:
            pts.pop()                                                                    # la forme est déjà refermée
        if len(pts) < MIN_POINTS:
            return None
    pts = [(round(a, 4), round(b, 4)) for a, b in pts]
    return pts if area(pts) >= MIN_AREA else None


def normalize(items, limit: int = MAX_SHAPES) -> list[Polygon]:
    """Liste de formes valides (les autres sont ignorées sans erreur : une valeur abîmée ne doit jamais empêcher la détection de tourner)."""
    out: list[Polygon] = []
    for it in list(items or [])[:limit]:
        poly = to_polygon(it)
        if poly:
            out.append(poly)
    return out


def bbox(poly: Polygon) -> list[float]:
    xs, ys = [p[0] for p in poly], [p[1] for p in poly]
    return [min(xs), min(ys), max(xs) - min(xs), max(ys) - min(ys)]


def rasterize(polys: list[Polygon], w: int, h: int, cover: bool = False) -> np.ndarray:
    """Masque booléen h × w : vrai là où se trouve l'une des formes.

    cover=False : un pixel est dedans si son CENTRE l'est (zones surveillées : au plus un demi-pixel d'écart).
    cover=True  : un pixel est dedans dès que la forme le TOUCHE (masques de confidentialité : on masque toujours un peu plus, jamais moins).
    """
    out = np.zeros((h, w), bool)
    offs = np.array([0.0, 0.5, 1.0 - 1e-6]) if cover else np.array([0.5])
    for poly in polys:
        if len(poly) < 3:
            continue
        xs = np.array([p[0] for p in poly]) * w
        ys = np.array([p[1] for p in poly]) * h
        r0, r1 = max(0, int(math.floor(ys.min()))), min(h, int(math.ceil(ys.max())))
        if r1 <= r0:
            continue
        rows = np.arange(r0, r1)
        yc = (rows[:, None] + offs[None, :]).reshape(-1)                                # les lignes d'échantillonnage
        rr = np.repeat(rows, len(offs))
        x1, y1, x2, y2 = xs, ys, np.roll(xs, -1), np.roll(ys, -1)
        with np.errstate(divide="ignore", invalid="ignore"):
            cross = (y1[None, :] <= yc[:, None]) & (y2[None, :] > yc[:, None]) | (y2[None, :] <= yc[:, None]) & (y1[None, :] > yc[:, None])      # arêtes qui coupent la ligne
            xc = x1[None, :] + (yc[:, None] - y1[None, :]) * (x2 - x1)[None, :] / (y2 - y1)[None, :]
        xc = np.where(cross, xc, np.inf)
        xc.sort(axis=1)
        diff = np.zeros((h, w + 1), np.int16)
        for k in range(0, xc.shape[1] - 1, 2):                                          # croisements pris deux par deux : entrée, sortie
            a, b = xc[:, k], xc[:, k + 1]
            ok = np.isfinite(b)
            if not ok.any():
                break
            a, b, r = a[ok], b[ok], rr[ok]
            if cover:
                s, e = np.floor(a), np.ceil(b)
            else:
                s, e = np.ceil(a - 0.5), np.floor(b - 0.5) + 1
            s, e = np.clip(s, 0, w).astype(int), np.clip(e, 0, w).astype(int)
            good = e > s
            np.add.at(diff, (r[good], s[good]), 1)
            np.add.at(diff, (r[good], e[good]), -1)
        out |= np.cumsum(diff, axis=1)[:, :w] > 0
    return out
