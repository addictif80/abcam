"""IA LOCALE : détection d'objets (personne, véhicule, animal) sur la machine, sans rien envoyer à un tiers.

Modèle : YOLOX (Megvii, licence Apache-2.0), format ONNX, exécuté par OpenCV (déjà une dépendance : aucun paquet de plus). Deux tailles :
  yolox_s    640 × 640, précis                (≈ 140 ms par image sur 4 cœurs)
  yolox_tiny 416 × 416, léger                 (≈  40 ms par image)
Les fichiers sont téléchargés à l'installation avec une somme de contrôle SHA-256 figée (install.sh, packaging/pins.env) et NE SONT JAMAIS lus s'ils ne correspondent pas.

Interface : même contrat que le fournisseur 1min.ai (`analyze(images) -> ProviderResult`). Le résultat est un texte JSON aux six clés exactes que valide `ai.parse_analysis` :
la validation stricte reste donc la MÊME pour tous les fournisseurs. La description est fabriquée ici à partir de comptes (jamais de texte libre, jamais d'identité).

Limites connues et assumées :
  - « colis » (package) n'existe pas dans les 80 classes du modèle : toujours faux avec ce fournisseur.
  - L'objet est reconnu d'après son apparence : un mannequin ou une affiche peut passer pour une personne ; un animal lointain peut échapper.
"""
from __future__ import annotations

import hashlib
import json
import logging
import os
import threading
import time
from dataclasses import dataclass
from pathlib import Path

import numpy as np

from .ai import AiError, ProviderResult

cv2 = None        # chargé à la première utilisation (voir _cv) : un OpenCV absent ou cassé ne doit jamais empêcher nvr-core de démarrer

log = logging.getLogger("nvr.localai")

# Modèles autorisés : nom → (fichier, taille d'entrée, SHA-256 attendu). Les sommes sont celles des publications officielles (YOLOX 0.1.1rc0).
MODELS = {
    "yolox_s": ("yolox_s.onnx", 640, "c5c2d13e59ae883e6af3b45daea64af4833a4951c92d116ec270d9ddbe998063"),
    "yolox_tiny": ("yolox_tiny.onnx", 416, "427cc366d34e27ff7a03e2899b5e3671425c262ea2291f88bb942bc1cc70b0f7"),
}
DEFAULT_MODEL = "yolox_s"
NMS_IOU = 0.45
MIN_AREA_FRAC = 0.0006           # une boîte plus petite que 0,06 % de l'image est du bruit
MAX_PIXELS = 40_000_000          # garde-fou : une image absurdement grande n'est pas décodée

# Classes COCO (indices) → type métier.
PERSON = {0}
VEHICLE = {1: "vélo", 2: "voiture", 3: "moto", 5: "bus", 7: "camion"}
ANIMAL = {14: "oiseau", 15: "chat", 16: "chien", 17: "cheval", 18: "mouton", 19: "vache", 20: "éléphant", 21: "ours", 22: "zèbre", 23: "girafe"}
RELEVANT = np.array(sorted(PERSON | set(VEHICLE) | set(ANIMAL)))
PLURALS = {"personne": "personnes", "voiture": "voitures", "camion": "camions", "bus": "bus", "moto": "motos", "vélo": "vélos", "oiseau": "oiseaux", "chat": "chats",
           "chien": "chiens", "cheval": "chevaux", "mouton": "moutons", "vache": "vaches", "éléphant": "éléphants", "ours": "ours", "zèbre": "zèbres", "girafe": "girafes"}


def _cv():
    global cv2
    if cv2 is None:
        try:
            import cv2 as _c
        except Exception:  # noqa: BLE001 — absent, incompatible avec le processeur…
            raise AiError("model") from None
        cv2 = _c
    return cv2


def model_path(models_dir: str | os.PathLike, name: str) -> Path:
    if name not in MODELS:
        raise AiError("config")
    return Path(models_dir) / MODELS[name][0]


def model_status(models_dir: str | os.PathLike, verify: bool = False) -> dict:
    """{nom: {present, ok}} — `ok` (somme de contrôle vérifiée) seulement si `verify` (lecture complète du fichier : à ne pas faire à chaque appel)."""
    out = {}
    for name, (fn, _size, sha) in MODELS.items():
        p = Path(models_dir) / fn
        present = p.is_file()
        ok = None
        if present and verify:
            ok = _sha256(p) == sha
        out[name] = {"present": present, "ok": ok}
    return out


def _sha256(p: Path) -> str:
    h = hashlib.sha256()
    with open(p, "rb") as f:
        for chunk in iter(lambda: f.read(1 << 20), b""):
            h.update(chunk)
    return h.hexdigest()


def _grid(size: int):
    """Grilles et pas de YOLOX (strides 8, 16, 32) : décodage des sorties brutes du réseau."""
    grids, strides = [], []
    for s in (8, 16, 32):
        n = size // s
        xv, yv = np.meshgrid(np.arange(n), np.arange(n))
        g = np.stack((xv, yv), 2).reshape(-1, 2).astype(np.float32)
        grids.append(g)
        strides.append(np.full((g.shape[0], 1), s, dtype=np.float32))
    return np.concatenate(grids, 0), np.concatenate(strides, 0)


@dataclass
class Detection:
    cls: int
    kind: str                    # person | vehicle | animal
    name: str                    # « personne », « voiture », …
    score: float                 # 0..1
    box: list                    # [x, y, largeur, hauteur] NORMALISÉS (0..1), comme les boîtes de mouvement

    def as_dict(self) -> dict:
        return {"kind": self.kind, "name": self.name, "score": round(self.score, 3), "box": [round(v, 4) for v in self.box]}


def nms(boxes: np.ndarray, scores: np.ndarray, iou_thr: float) -> list[int]:
    """Suppression des doublons (boîtes [x1, y1, x2, y2]) : on garde la plus sûre, on retire celles qui la recouvrent trop."""
    order = scores.argsort()[::-1]
    keep: list[int] = []
    while order.size:
        i = int(order[0])
        keep.append(i)
        if order.size == 1:
            break
        rest = order[1:]
        xx1 = np.maximum(boxes[i, 0], boxes[rest, 0]); yy1 = np.maximum(boxes[i, 1], boxes[rest, 1])
        xx2 = np.minimum(boxes[i, 2], boxes[rest, 2]); yy2 = np.minimum(boxes[i, 3], boxes[rest, 3])
        inter = np.maximum(0.0, xx2 - xx1) * np.maximum(0.0, yy2 - yy1)
        area_i = (boxes[i, 2] - boxes[i, 0]) * (boxes[i, 3] - boxes[i, 1])
        area_r = (boxes[rest, 2] - boxes[rest, 0]) * (boxes[rest, 3] - boxes[rest, 1])
        iou = inter / np.maximum(area_i + area_r - inter, 1e-9)
        order = rest[iou <= iou_thr]
    return keep


def decode(raw: np.ndarray, size: int, ratio: float, img_w: int, img_h: int, min_conf: float) -> list[Detection]:
    """Sorties brutes (1, N, 85) → détections pertinentes, filtrées et dédoublonnées. Fonction pure : testable sans modèle."""
    out = np.array(raw[0], dtype=np.float32, copy=True)
    grids, strides = _grid(size)
    if out.shape[0] != grids.shape[0] or out.shape[1] < 6:
        raise AiError("bad_response")
    out[:, :2] = (out[:, :2] + grids) * strides
    out[:, 2:4] = np.exp(np.clip(out[:, 2:4], -10, 10)) * strides
    cls_scores = out[:, 5:]
    best = cls_scores.argmax(1)                                            # la meilleure classe parmi les 80 : une chaise reste une chaise, elle ne devient pas un chat faute de mieux
    scores = out[:, 4] * cls_scores[np.arange(cls_scores.shape[0]), best]
    keep = (scores >= min_conf) & np.isin(best, RELEVANT)
    if not keep.any():
        return []
    o, sc, cl = out[keep], scores[keep], best[keep]
    cx, cy, w, h = o[:, 0], o[:, 1], o[:, 2], o[:, 3]
    boxes = np.stack([(cx - w / 2) / ratio, (cy - h / 2) / ratio, (cx + w / 2) / ratio, (cy + h / 2) / ratio], 1)
    boxes[:, [0, 2]] = boxes[:, [0, 2]].clip(0, img_w)
    boxes[:, [1, 3]] = boxes[:, [1, 3]].clip(0, img_h)
    dets: list[Detection] = []
    for c in np.unique(cl):                                                # dédoublonnage PAR classe : une personne devant une voiture ne supprime pas la voiture
        idx = np.where(cl == c)[0]
        for k in nms(boxes[idx], sc[idx], NMS_IOU):
            x1, y1, x2, y2 = boxes[idx[k]]
            bw, bh = x2 - x1, y2 - y1
            if bw <= 1 or bh <= 1 or (bw * bh) / (img_w * img_h) < MIN_AREA_FRAC:
                continue
            c = int(c)
            kind, name = ("person", "personne") if c in PERSON else (("vehicle", VEHICLE[c]) if c in VEHICLE else ("animal", ANIMAL[c]))
            dets.append(Detection(c, kind, name, float(sc[idx[k]]), [float(x1 / img_w), float(y1 / img_h), float(bw / img_w), float(bh / img_h)]))
    dets.sort(key=lambda d: -d.score)
    return dets


class Yolox:
    """Un modèle chargé, utilisable par un seul fil à la fois (verrou) : le réseau d'OpenCV n'est pas réentrant."""

    def __init__(self, models_dir: str | os.PathLike, name: str = DEFAULT_MODEL, threads: int = 2):
        if name not in MODELS:
            raise AiError("config")
        fn, self.size, sha = MODELS[name]
        self.name = name
        p = Path(models_dir) / fn
        if not p.is_file():
            raise AiError("model")
        if _sha256(p) != sha:                                              # un fichier modifié ou tronqué n'est JAMAIS chargé
            log.error("modèle %s : somme de contrôle différente, refusé", fn)
            raise AiError("model")
        c = _cv()
        try:
            self.net = c.dnn.readNetFromONNX(str(p))
        except c.error:
            raise AiError("model") from None
        self.lock = threading.Lock()
        self.threads = max(1, int(threads))

    def detect(self, jpeg: bytes, min_conf: float) -> list[Detection]:
        c = _cv()
        try:
            img = c.imdecode(np.frombuffer(jpeg, np.uint8), c.IMREAD_COLOR) if jpeg else None
            if img is None or img.shape[0] * img.shape[1] > MAX_PIXELS:
                raise AiError("config")
            h, w = img.shape[:2]
            ratio = min(self.size / h, self.size / w)
            rs = c.resize(img, (max(1, int(w * ratio)), max(1, int(h * ratio))), interpolation=c.INTER_LINEAR)
        except c.error:
            raise AiError("config") from None                              # image illisible : jamais une exception brute qui laisserait l'événement « en attente »
        pad = np.full((self.size, self.size, 3), 114, np.uint8)
        pad[: rs.shape[0], : rs.shape[1]] = rs
        blob = pad.transpose(2, 0, 1)[None].astype(np.float32)             # YOLOX : BGR, valeurs 0..255, sans normalisation
        with self.lock:
            prev = c.getNumThreads()
            c.setNumThreads(self.threads)                                # l'enregistrement passe avant : l'analyse ne prend pas tous les cœurs
            try:
                self.net.setInput(blob)
                raw = self.net.forward()
            except c.error:
                raise AiError("model") from None
            finally:
                c.setNumThreads(prev)
        return decode(raw, self.size, ratio, w, h, min_conf)


def describe(counts: dict[str, int]) -> str:
    """Description FRANÇAISE fabriquée à partir de comptes : jamais de texte libre, jamais d'identité."""
    if not counts:
        return "Aucune personne, aucun véhicule ni animal reconnu."
    parts = [f"{n} {name if n == 1 else PLURALS.get(name, name + 's')}" for name, n in sorted(counts.items(), key=lambda kv: (-kv[1], kv[0]))]
    return ("Détecté : " + ", ".join(parts) + ".")[:140]


class LocalProvider:
    """Même contrat que `OneMinProvider` : `analyze(images) -> ProviderResult` (texte JSON aux six clés exactes), `test()`."""

    name = "local"

    def __init__(self, models_dir: str | os.PathLike, model: str = DEFAULT_MODEL, min_conf: int = 45, threads: int = 2):
        self.detector = Yolox(models_dir, model, threads)
        self.model = model
        self.label = f"{model} (local)"
        self.min_conf = max(0.05, min(0.95, int(min_conf) / 100.0))
        self.last_detections: list[Detection] = []

    def analyze(self, images: list[bytes]) -> ProviderResult:
        if not images:
            raise AiError("config")
        best: dict[str, int] = {}
        top, kinds, all_dets = 0.0, {"person": False, "vehicle": False, "animal": False}, []
        for jpg in images:
            dets = self.detector.detect(jpg, self.min_conf)
            per: dict[str, int] = {}
            for d in dets:
                per[d.name] = per.get(d.name, 0) + 1
                kinds[d.kind] = True
                top = max(top, d.score)
                all_dets.append(d)
            for k, n in per.items():
                best[k] = max(best.get(k, 0), n)                             # le plus grand nombre vu sur UNE image (pas la somme : les images se recouvrent dans le temps)
        self.last_detections = all_dets
        obj = {"person": kinds["person"], "vehicle": kinds["vehicle"], "animal": kinds["animal"], "package": False,
               "confidence": int(round(top * 100)), "description": describe(best)}
        return ProviderResult(json.dumps(obj, ensure_ascii=False))

    def test(self) -> ProviderResult:
        """Test : une image synthétique passe tout le chemin (décodage, réseau, extraction). Prouve que le modèle est lisible et donne le temps d'une analyse."""
        img = np.full((360, 640, 3), 90, np.uint8)
        ok, buf = _cv().imencode(".jpg", img)
        if not ok:
            raise AiError("config")
        t0 = time.monotonic()
        self.detector.detect(buf.tobytes(), self.min_conf)
        return ProviderResult(json.dumps({"ms": int((time.monotonic() - t0) * 1000)}))
