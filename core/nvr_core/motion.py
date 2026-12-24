"""Détection de mouvement locale (flux SECONDAIRE, faible résolution, images en niveaux de gris).
Principe : différence entre l'image courante et celle d'il y a 0,5 s (2 images à 4 i/s), pixels « changés » = écart > seuil, dans les zones actives
et hors masques ; un événement démarre quand la surface changée dépasse un minimum pendant quelques images, et se termine après un temps calme.
Pas de fond appris : donc pas d'« effet fantôme » (un objet qui part ou s'arrête ne continue pas d'être vu comme un mouvement).
Aucune classification ici : « mouvement » seulement (l'IA de la phase 5 enrichit ensuite)."""
from dataclasses import dataclass, field

import numpy as np

W, H = 160, 90                       # résolution d'analyse (16:9)
ANALYSIS_FPS = 4


@dataclass
class DetectCfg:
    enabled: bool = False
    sensitivity: int = 5                          # 1 (peu sensible) … 10 (très sensible)
    zones: list = field(default_factory=list)     # rectangles actifs normalisés [x, y, l, h] ; vide = toute l'image
    masks: list = field(default_factory=list)     # masques (vie privée, ciel, arbres…) normalisés [x, y, l, h], exclus de l'analyse
    quiet_s: float = 6.0                          # calme nécessaire pour clore un événement
    gap_s: float = 10.0                           # un nouveau mouvement dans ce délai prolonge le même événement
    min_event_s: float = 1.0

    @property
    def pixel_threshold(self) -> float:
        return float(np.interp(self.sensitivity, [1, 10], [48, 12]))

    @property
    def min_area(self) -> float:
        """Part minimale de la zone surveillée qui doit changer."""
        return float(np.interp(self.sensitivity, [1, 10], [0.020, 0.002]))


def parse_detect(raw) -> DetectCfg:
    if not isinstance(raw, dict):
        return DetectCfg()
    def rects(v):
        out = []
        for r in (v or [])[:16]:
            try:
                x, y, w, h = (float(t) for t in r)
                if 0 <= x < 1 and 0 <= y < 1 and 0 < w <= 1 and 0 < h <= 1:
                    out.append([x, y, min(w, 1 - x), min(h, 1 - y)])
            except (TypeError, ValueError):
                continue
        return out
    return DetectCfg(bool(raw.get("enabled")), max(1, min(10, int(raw.get("sensitivity") or 5))), rects(raw.get("zones")), rects(raw.get("masks")),
                     max(2.0, min(120.0, float(raw.get("quiet_s") or 6))), max(2.0, min(120.0, float(raw.get("gap_s") or 10))))


def build_mask(cfg: DetectCfg) -> np.ndarray:
    """Masque booléen H×W des pixels analysés : zones actives (ou tout) moins les masques."""
    m = np.zeros((H, W), bool) if cfg.zones else np.ones((H, W), bool)
    for x, y, w, h in cfg.zones:
        m[int(y * H):max(int(y * H) + 1, int((y + h) * H + .999)), int(x * W):max(int(x * W) + 1, int((x + w) * W + .999))] = True
    for x, y, w, h in cfg.masks:
        m[int(y * H):max(int(y * H) + 1, int((y + h) * H + .999)), int(x * W):max(int(x * W) + 1, int((x + w) * W + .999))] = False
    return m


@dataclass
class Detection:
    kind: str                 # "start" | "end"
    at: float
    bbox: list | None = None  # [x, y, l, h] normalisé, SEULEMENT si la position est fiable (région compacte)
    area: float = 0.0         # part de la zone qui a changé (pour la confiance)


class Analyzer:
    """Entrée : images H×W uint8 + heure. Sortie : événements de démarrage / fin. Aucune E/S : testable avec des images synthétiques."""

    GLOBAL = 0.55            # au-delà, changement GLOBAL (lumière, bascule jour/nuit, caméra qui bouge) : ignoré
    CONFIRM = 2              # images consécutives nécessaires
    LAG = 2                  # comparaison avec l'image d'il y a LAG images

    def __init__(self, cfg: DetectCfg):
        self.cfg = cfg
        self.mask = build_mask(cfg)
        self.area_px = max(1, int(self.mask.sum()))
        self.hist: list[np.ndarray] = []
        self.streak = 0
        self.last_motion = 0.0
        self.active = False
        self.start_at = 0.0
        self.peak_area = 0.0
        self.settle = 0      # images à ignorer après un changement global / un mouvement de caméra

    def reset(self) -> None:
        """Après un mouvement de caméra (PTZ) : l'historique n'est plus comparable."""
        self.hist, self.streak, self.settle = [], 0, 2

    def feed(self, frame: np.ndarray, now: float) -> list[Detection]:
        out: list[Detection] = []
        f = frame.astype(np.float32)
        self.hist.append(f)
        if len(self.hist) > self.LAG + 1:
            self.hist.pop(0)
        if len(self.hist) <= self.LAG:
            return out
        changed = (np.abs(f - self.hist[0]) > self.cfg.pixel_threshold) & self.mask
        # Filtre spatial : un bloc 2×2 ne compte que si au moins 3 de ses 4 pixels ont changé (le bruit isolé disparaît)
        blocks = changed.reshape(H // 2, 2, W // 2, 2).sum(axis=(1, 3)) >= 3
        area = float(blocks.sum()) * 4 / self.area_px
        if self.settle > 0:
            self.settle -= 1
            return out
        if area > self.GLOBAL:                                  # changement global : on ne déclenche pas
            self.streak, self.settle = 0, self.LAG + 1
            return out
        if area >= self.cfg.min_area:
            self.streak += 1
            self.last_motion = now
            self.peak_area = max(self.peak_area, area)
            if not self.active and self.streak >= self.CONFIRM:
                self.active, self.start_at = True, now
                out.append(Detection("start", now, self._bbox(blocks), area))
        else:
            self.streak = 0
            if self.active and now - self.last_motion >= self.cfg.quiet_s:
                self.active = False
                if now - self.start_at >= self.cfg.min_event_s:
                    out.append(Detection("end", self.last_motion, None, self.peak_area))
                self.peak_area = 0.0
        return out

    def _bbox(self, blocks: np.ndarray) -> list | None:
        """Cadre autour du mouvement, seulement s'il est FIABLE : région compacte (bien remplie), pas trop grande."""
        ys, xs = np.where(blocks)
        if len(xs) < 3:
            return None
        x0, x1, y0, y1 = xs.min(), xs.max() + 1, ys.min(), ys.max() + 1
        fill = len(xs) / ((x1 - x0) * (y1 - y0))
        if fill < 0.30 or (x1 - x0) * (y1 - y0) * 4 > 0.5 * W * H:   # éparpillé (bruit, plusieurs sources) ou immense : pas de cadre plutôt qu'un faux cadre
            return None
        bw, bh = W // 2, H // 2
        return [round(x0 / bw, 4), round(y0 / bh, 4), round((x1 - x0) / bw, 4), round((y1 - y0) / bh, 4)]


def confidence(area: float, cfg: DetectCfg) -> int:
    """Confiance (0–100) du mouvement : combien la surface changée dépasse le minimum requis."""
    return int(max(30, min(95, 40 + 55 * min(1.0, (area / max(cfg.min_area, 1e-6) - 1) / 4))))
