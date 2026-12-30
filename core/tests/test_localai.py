"""IA LOCALE (YOLOX par OpenCV) : décodage et dédoublonnage (fonctions pures, sans modèle), description, intégrité des fichiers du modèle, et — si les modèles et des images d'essai
sont présents — détection réelle, masques appliqués avant analyse, AUCUNE connexion réseau, et indépendance de l'événement.

Les modèles viennent de NVR_FACE_MODELS (dossier de install.sh : /opt/nvr/models). Les images d'essai (non versionnées : leur licence n'est pas la nôtre) viennent de NVR_TEST_IMAGES :
un dossier contenant zidane.jpg (2 personnes) et bus.jpg (4 personnes et un bus), p. ex. celles de https://github.com/ultralytics/yolov5/tree/master/data/images ; sinon ces essais sont ignorés."""
import json
import os
import shutil
import socket
from pathlib import Path

import numpy as np
import pytest

from nvr_core import ai as aim
from nvr_core import localai
from nvr_core.ai import AiError, AiManager, CamAi, GlobalAi, parse_analysis
from nvr_core.localai import LocalProvider, decode, describe, nms

MODELS = Path(os.environ.get("NVR_FACE_MODELS", "/opt/nvr/models"))
IMAGES = Path(os.environ.get("NVR_TEST_IMAGES", "/nonexistent"))
need_models = pytest.mark.skipif(not (MODELS / "yolox_s.onnx").is_file(), reason="modèles YOLOX absents (NVR_FACE_MODELS)")
need_images = pytest.mark.skipif(not (IMAGES / "zidane.jpg").is_file() or not (IMAGES / "bus.jpg").is_file(), reason="images d'essai absentes (NVR_TEST_IMAGES)")


# ---- décodage : fonctions pures -----------------------------------------------------------------------------------------------------------------------

def raw_with(size, items):
    """Sorties brutes (1, N, 85) où chaque item (cx, cy, w, h en pixels du réseau, classe COCO, objectness, probabilité de classe) est placé sur l'ancre la plus proche."""
    grids, strides = localai._grid(size)
    out = np.zeros((1, grids.shape[0], 85), np.float32)
    out[:, :, 4] = 0.0
    out[:, :, 5:] = 0.0
    out[0, :, 2:4] = -10.0                                                         # exp(-10) ≈ 0 : ancres vides
    for cx, cy, w, h, cls, obj, prob in items:
        centers = (grids + 0.5) * strides
        i = int(np.argmin(np.abs(centers[:, 0] - cx) + np.abs(centers[:, 1] - cy) + (strides[:, 0] != 32) * 1e6))        # une ancre à grand pas (32) : exacte à ±16 px
        out[0, i, 0:2] = (np.array([cx, cy]) / strides[i]) - grids[i]
        out[0, i, 2:4] = np.log(np.array([w, h]) / strides[i])
        out[0, i, 4] = obj
        out[0, i, 5 + cls] = prob
    return out


def test_decode_boite_normalisee_et_type():
    raw = raw_with(640, [(320, 320, 160, 320, 0, 0.9, 0.9)])                       # une personne au centre de l'image 640×640 (sans marge : ratio 1)
    d = decode(raw, 640, 1.0, 640, 640, 0.45)
    assert len(d) == 1 and d[0].kind == "person" and d[0].name == "personne" and 0.8 <= d[0].score <= 0.82
    x, y, w, h = d[0].box
    assert abs(x - 0.375) < 0.04 and abs(y - 0.25) < 0.04 and abs(w - 0.25) < 0.01 and abs(h - 0.5) < 0.01              # [x, y, largeur, hauteur] normalisés


def test_decode_ratio_et_bandes_de_marge():
    """Image 1280×720 réduite à 640×360 (ratio 0,5) : une personne vue en (320, 180, 100×200) sur le réseau est en (640, 360, 200×400) dans l'image d'origine."""
    raw = raw_with(640, [(320, 180, 100, 200, 0, 0.95, 0.95)])
    d = decode(raw, 640, 0.5, 1280, 720, 0.45)
    assert len(d) == 1
    x, y, w, h = d[0].box
    assert abs(w - 200 / 1280) < 0.01 and abs(h - 400 / 720) < 0.02


def test_classes_pertinentes_seulement_et_types():
    raw = raw_with(640, [(100, 100, 80, 80, 56, 0.99, 0.99),            # chaise : ignorée
                         (300, 100, 120, 80, 2, 0.9, 0.9),              # voiture
                         (500, 100, 60, 60, 16, 0.9, 0.9),              # chien
                         (100, 400, 60, 120, 0, 0.9, 0.9),              # personne
                         (300, 400, 120, 80, 5, 0.9, 0.9),              # bus
                         (500, 400, 80, 40, 28, 0.99, 0.99)])           # valise : le « colis » n'existe pas dans ce modèle
    d = decode(raw, 640, 1.0, 640, 640, 0.45)
    assert sorted((x.kind, x.name) for x in d) == [("animal", "chien"), ("person", "personne"), ("vehicle", "bus"), ("vehicle", "voiture")]


def test_seuil_de_confiance_et_petites_boites():
    raw = raw_with(640, [(320, 320, 160, 320, 0, 0.6, 0.6)])                       # 0,36
    assert decode(raw, 640, 1.0, 640, 640, 0.45) == [] and len(decode(raw, 640, 1.0, 640, 640, 0.30)) == 1
    tiny = raw_with(640, [(320, 320, 6, 6, 0, 0.95, 0.95)])                         # 6 × 6 px : du bruit
    assert decode(tiny, 640, 1.0, 640, 640, 0.45) == []


def test_doublons_supprimes_par_classe_sans_effacer_une_autre_classe():
    boxes = np.array([[0, 0, 100, 100], [5, 5, 105, 105], [300, 300, 400, 400]], dtype=np.float32)
    assert nms(boxes, np.array([0.9, 0.8, 0.7]), 0.45) == [0, 2]                    # le doublon (IoU élevé) disparaît, l'éloigné reste
    raw = raw_with(640, [(304, 304, 160, 160, 0, 0.9, 0.9), (336, 336, 160, 160, 2, 0.8, 0.8)])      # deux ancres voisines, boîtes qui se recouvrent presque entièrement
    kinds = sorted(x.kind for x in decode(raw, 640, 1.0, 640, 640, 0.45))
    assert kinds == ["person", "vehicle"]                                          # une personne DEVANT une voiture : les deux restent


def test_sortie_inattendue_refusee():
    with pytest.raises(AiError) as e:
        decode(np.zeros((1, 123, 85), np.float32), 640, 1.0, 640, 640, 0.45)
    assert e.value.code == "bad_response"
    with pytest.raises(AiError):
        decode(np.zeros((1, 8400, 3), np.float32), 640, 1.0, 640, 640, 0.45)


def test_description_francaise_fabriquee_sans_texte_libre():
    assert describe({}) == "Aucune personne, aucun véhicule ni animal reconnu."
    assert describe({"personne": 1}) == "Détecté : 1 personne."
    assert describe({"personne": 2, "voiture": 1, "chien": 3}) == "Détecté : 3 chiens, 2 personnes, 1 voiture."
    assert len(describe({k: 99 for k in localai.PLURALS})) <= 140
    for txt in (describe({"personne": 2}), describe({})):                          # exactement ce que la validation stricte accepte
        assert parse_analysis(json.dumps({"person": True, "vehicle": False, "animal": False, "package": False, "confidence": 80, "description": txt})).description == txt


def test_parametres_globaux_du_fournisseur():
    g = aim.parse_global({"enabled": True, "provider": "local", "local_model": "yolox_tiny", "local_conf": 60})
    assert (g.provider, g.local_model, g.local_conf, g.usable) == ("local", "yolox_tiny", 60, True)
    g = aim.parse_global({"enabled": True, "provider": "n'importe quoi", "local_model": "../../etc/passwd", "local_conf": 5000})
    assert (g.provider, g.local_model, g.local_conf, g.usable) == ("1min", "yolox_s", 90, False)                       # inconnu : 1min.ai (clé exigée), modèle par défaut, seuil borné
    assert aim.parse_global({"enabled": True, "provider": "1min", "api_key": "k"}).usable is True
    assert aim.parse_global({"provider": "local", "local_conf": "abc"}).local_conf == 45


# ---- intégrité des fichiers du modèle ---------------------------------------------------------------------------------------------------------------------

def test_modele_absent_ou_inconnu_refuse(tmp_path):
    with pytest.raises(AiError) as e:
        LocalProvider(tmp_path, "yolox_s")
    assert e.value.code == "model"
    with pytest.raises(AiError) as e:
        LocalProvider(tmp_path, "../autre")
    assert e.value.code == "config"
    assert localai.model_status(tmp_path)["yolox_s"] == {"present": False, "ok": None}


def test_fichier_altere_jamais_charge(tmp_path):
    (tmp_path / "yolox_s.onnx").write_bytes(b"pas un modele" * 1000)
    with pytest.raises(AiError) as e:
        LocalProvider(tmp_path, "yolox_s")
    assert e.value.code == "model"
    assert localai.model_status(tmp_path, verify=True)["yolox_s"] == {"present": True, "ok": False}


@need_models
def test_une_modification_d_un_seul_octet_est_refusee(tmp_path):
    shutil.copy(MODELS / "yolox_s.onnx", tmp_path / "yolox_s.onnx")
    assert localai.model_status(tmp_path, verify=True)["yolox_s"]["ok"] is True
    with open(tmp_path / "yolox_s.onnx", "r+b") as f:
        f.seek(1000)
        b = f.read(1)
        f.seek(1000)
        f.write(bytes([b[0] ^ 1]))
    with pytest.raises(AiError) as e:
        LocalProvider(tmp_path, "yolox_s")
    assert e.value.code == "model"


# ---- détection réelle -------------------------------------------------------------------------------------------------------------------------------------

@need_models
@need_images
@pytest.mark.parametrize("name", ["yolox_s", "yolox_tiny"])
def test_detection_reelle(name):
    p = LocalProvider(MODELS, name, 45)
    a = parse_analysis(p.analyze([(IMAGES / "zidane.jpg").read_bytes()]).text)
    assert a.person and not a.vehicle and not a.animal and not a.package and a.confidence >= 70 and a.description == "Détecté : 2 personnes."
    a = parse_analysis(p.analyze([(IMAGES / "bus.jpg").read_bytes()]).text)
    assert a.person and a.vehicle and a.description.startswith("Détecté :") and "bus" in a.description and a.primary == "person"
    assert all(0 <= v <= 1 for d in p.last_detections for v in d.box)


@need_models
def test_image_vide_aucun_objet_et_image_invalide():
    p = LocalProvider(MODELS, "yolox_tiny", 45)
    import cv2
    ok, buf = cv2.imencode(".jpg", np.full((360, 640, 3), 90, np.uint8))
    a = parse_analysis(p.analyze([buf.tobytes()]).text)
    assert not any(a.labels.values()) and a.confidence == 0 and a.primary == "motion"
    for bad in (b"", b"pas une image", b"\xff\xd8\xff"):
        with pytest.raises(AiError) as e:
            p.analyze([bad])
        assert e.value.code == "config"
    with pytest.raises(AiError):
        p.analyze([])
    t = json.loads(p.test().text)
    assert 0 < t["ms"] < 5000


@need_models
@need_images
def test_plusieurs_images_le_plus_grand_nombre_vu_sur_une_image():
    p = LocalProvider(MODELS, "yolox_tiny", 45)
    z, b = (IMAGES / "zidane.jpg").read_bytes(), (IMAGES / "bus.jpg").read_bytes()
    a = parse_analysis(p.analyze([z, z, z]).text)
    assert a.description == "Détecté : 2 personnes."                                # trois fois la même scène : 2 personnes, pas 6
    a = parse_analysis(p.analyze([z, b]).text)
    assert a.person and a.vehicle


# ---- dans le gestionnaire : rien ne sort, l'événement ne dépend jamais de l'IA, masques appliqués avant analyse -------------------------------------------------

class Clock:
    def __call__(self):
        return 1_800_000_000.0


@pytest.fixture
def lmgr(db, monkeypatch):
    img = (IMAGES / "zidane.jpg").read_bytes() if (IMAGES / "zidane.jpg").is_file() else b"\xff\xd8\xff"
    m = AiManager(db, lambda cam: img, clock=Clock(), frame_gap=0.0, models_dir=str(MODELS))
    m.thread = __import__("threading").current_thread()
    m.event = lambda: db.execute("INSERT INTO events (camera_id, started_at, type, confidence, source, locked) VALUES (1, ?, 'motion', 40, 'motion', 0)", ("2026-12-27 10:00:00.000",))
    m.row = lambda eid: db.one("SELECT * FROM events WHERE id = ?", (eid,))
    m.run_one = lambda eid: m.process(*m.q.get_nowait())
    m.conf = lambda masks=None, models=None, **kw: m.configure(GlobalAi(True, "", "x", 0, "Europe/Paris", provider="local", local_model="yolox_tiny", **kw), {1: aim.parse_cam({"enabled": True, "images": 1, "min_interval_s": 5}, None, masks)})
    yield m
    m.shutdown()


@need_models
@need_images
def test_analyse_locale_sans_aucune_connexion_reseau(lmgr, db, monkeypatch):
    def no_net(*a, **k):
        raise AssertionError("connexion réseau pendant l'IA locale")
    monkeypatch.setattr(socket.socket, "connect", no_net)
    monkeypatch.setattr(socket, "create_connection", no_net)
    lmgr.conf()
    eid = lmgr.event()
    assert lmgr.submit(eid, 1, lmgr.clock()) == "pending"
    lmgr.run_one(eid)
    e = lmgr.row(eid)
    assert (e["type"], e["ai_status"], e["ai_model"], e["source"]) == ("person", "done", "yolox_tiny (local)", "ai") and e["description"] == "Détecté : 2 personnes."
    lg = db.one("SELECT * FROM ai_log")
    assert lg["bytes"] == 0 and lg["model"] == "yolox_tiny (local)" and lg["outcome"] == "ok"                   # rien n'est parti : 0 octet
    assert lmgr.status()["provider"] == "local" and lmgr.status()["local_models"]["yolox_tiny"] is True


@need_models
@need_images
def test_masque_applique_avant_l_analyse_locale(lmgr, db):
    lmgr.conf(masks=[[0.0, 0.0, 1.0, 1.0]])                                         # toute l'image masquée : l'IA ne voit rien
    eid = lmgr.event(); lmgr.submit(eid, 1, lmgr.clock()); lmgr.run_one(eid)
    e = lmgr.row(eid)
    assert e["ai_status"] == "none" and e["type"] == "motion"


@need_models
def test_modele_absent_l_evenement_reste_intact(tmp_path, db):
    m = AiManager(db, lambda cam: b"\xff\xd8\xff\xe0" + b"0" * 100, clock=Clock(), frame_gap=0.0, models_dir=str(tmp_path))                 # dossier sans modèle
    m.thread = __import__("threading").current_thread()
    m.configure(GlobalAi(True, "", "x", 0, "Europe/Paris", provider="local"), {1: aim.parse_cam({"enabled": True, "images": 1, "min_interval_s": 5})})
    eid = db.execute("INSERT INTO events (camera_id, started_at, type, confidence, source, locked) VALUES (1, ?, 'motion', 40, 'motion', 0)", ("2026-12-27 10:00:00.000",))
    assert m.active(1) is True
    m.submit(eid, 1, m.clock())
    try:
        m.process(*m.q.get_nowait())
    except Exception:  # noqa: BLE001 — la file se vide même si l'image d'essai est invalide
        pass
    e = db.one("SELECT * FROM events WHERE id = ?", (eid,))
    assert e["type"] == "motion" and e["source"] == "motion" and e["ai_status"] == "failed"                  # l'événement reste tel quel, enregistré et notifiable


# ---- API du service : test du modèle local ----------------------------------------------------------------------------------------------------------------

def _service(tmp_path, monkeypatch, models):
    from nvr_core.api import Config, Service
    rt = tmp_path / "runtime.json"
    rt.write_text(json.dumps({"scan_subnets": ["192.168.1.0/24"]}))
    monkeypatch.setenv("NVR_RUNTIME_JSON", str(rt))
    monkeypatch.setenv("NVR_STORAGE_ROOT", str(tmp_path))
    monkeypatch.setenv("NVR_FACE_MODELS", str(models))
    return Service(Config())


@need_models
def test_api_test_du_modele_local(tmp_path, monkeypatch):
    s = _service(tmp_path, monkeypatch, MODELS)
    code, r = s.dispatch("POST", "/ai/test", {"provider": "local", "local_model": "yolox_tiny"})
    assert code == 200 and r["ok"] is True and r["model"] == "yolox_tiny (local)" and r["latency_ms"] >= 0                       # aucune clé exigée
    code, r = s.dispatch("POST", "/ai/test", {"provider": "local", "local_model": "pas-un-modele"})
    assert code == 200 and r["ok"] is True and r["model"] == "yolox_s (local)"                                                   # nom inconnu : modèle par défaut, jamais un chemin


def test_api_test_du_modele_local_absent_ou_altere(tmp_path, monkeypatch):
    empty = tmp_path / "vide"
    empty.mkdir()
    s = _service(tmp_path, monkeypatch, empty)
    assert s.dispatch("POST", "/ai/test", {"provider": "local"})[1] == {"ok": False, "code": "model", "reason": "absent"}
    (empty / "yolox_s.onnx").write_bytes(b"x" * 100)
    code, r = s.dispatch("POST", "/ai/test", {"provider": "local"})
    assert code == 200 and r["ok"] is False and r["code"] == "model"
