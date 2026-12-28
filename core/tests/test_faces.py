"""Reconnaissance de visages : regroupement, noms, passages, conservation, suppression. Moteur SIMULÉ (empreintes fabriquées) ; un essai avec les vrais modèles suit si présents."""
import os
import time
from datetime import datetime, timedelta, timezone
from pathlib import Path

import numpy as np
import pytest

from nvr_core import faces as fc
from nvr_core.db import to_db

NOW = datetime(2026, 12, 28, 21, 30, 0, tzinfo=timezone.utc)          # 22 h 30 à Paris


def vec(seed: int, noise: float = 0.0, base=None) -> np.ndarray:
    rng = np.random.default_rng(seed)
    v = rng.normal(size=128) if base is None else base + rng.normal(size=128) * noise
    return fc._norm(v)


def near(v: np.ndarray, target_sim: float, seed: int) -> np.ndarray:
    """Vecteur de ressemblance (cosinus) exacte `target_sim` avec v."""
    rng = np.random.default_rng(seed)
    o = rng.normal(size=128)
    o -= (o @ v) * v
    o = fc._norm(o)
    return fc._norm(target_sim * v + np.sqrt(1 - target_sim ** 2) * o)


class FakeEngine:
    def __init__(self):
        self.next: list[fc.Face] = []

    def decode(self, jpeg):
        return np.zeros((100, 100, 3), np.uint8)

    def faces(self, img):
        out, self.next = self.next, []
        return out


def face(emb, size=120, sharp=80.0, score=0.97):
    return fc.Face((10, 10, size, size), score, emb, b"\xff\xd8fakejpeg", sharp, size)


@pytest.fixture
def env(db, tmp_path):
    root = tmp_path / "vol"
    (root / "faces").mkdir(parents=True)
    t = [NOW.timestamp()]
    eng = FakeEngine()
    f = fc.Faces(db, str(root), eng, grab=lambda cam: b"jpeg", clock=lambda: t[0])
    f.configure(True, {1, 2}, 7)
    f.stop_evt.set()                                                       # on pilote à la main : pas de fil de travail
    ev = [0]

    def event(cam=1):
        ev[0] += 1
        db.execute("INSERT INTO events (id, camera_id, started_at, type, source, locked) VALUES (?,?,?, 'motion','motion',0)", (ev[0], cam, to_db(datetime.fromtimestamp(t[0], timezone.utc))))
        return ev[0]
    return type("E", (), {"f": f, "eng": eng, "db": db, "root": root, "t": t, "event": staticmethod(event)})


def seen(env, emb, cam=1, **kw):
    eid = env.event(cam)
    env.eng.next = [face(emb, **kw)]
    n, named = env.f.analyse(b"x", cam, eid)
    return eid, n, named


def person_ids(db):
    return [r["id"] for r in db.query("SELECT id FROM persons ORDER BY id")]


def test_inactif_par_defaut_et_sans_moteur(db, tmp_path):
    f = fc.Faces(db, str(tmp_path), None)
    f.configure(True, {1})
    assert not f.enabled and not f.active_for(1)                                     # pas de moteur : fonction éteinte, aucune erreur (le fil de conservation tourne quand même)
    f.shutdown()
    f.submit(1, 1, time.time())
    assert f.heap == []
    g = fc.Faces(db, str(tmp_path), FakeEngine())
    g.configure(False, {1})
    assert not g.active_for(1)
    g.configure(True, {2})
    assert g.active_for(2) and not g.active_for(1)                                    # activée caméra par caméra
    g.shutdown()


def test_un_visage_inconnu_cree_une_personne_anonyme_puis_se_regroupe(env):
    a = vec(1)
    seen(env, a)
    assert len(person_ids(env.db)) == 1 and env.db.one("SELECT name FROM persons")["name"] is None
    seen(env, near(a, 0.7, 11))                                                        # même personne, autre prise
    assert len(person_ids(env.db)) == 1
    seen(env, vec(2))                                                                  # quelqu'un d'autre
    assert len(person_ids(env.db)) == 2
    assert env.db.one("SELECT COUNT(*) AS n FROM face_sightings WHERE person_id = 1")["n"] == 2
    assert env.f.counts(1) == {"total": 2, "today": 2}


def test_personne_nommee_reconnue_seulement_si_forte_ressemblance_et_sans_ambiguite(env):
    a = vec(1)
    seen(env, a)
    env.db.execute("UPDATE persons SET name = 'Marie', named_at = ?, updated_at = ? WHERE id = 1", (to_db(NOW), to_db(NOW + timedelta(seconds=1))))
    eid, n, named = seen(env, near(a, 0.80, 5))
    assert named is True and len(person_ids(env.db)) == 1                              # reconnue : nom annonçable
    eid, n, named = seen(env, near(a, 0.42, 6))                                        # trop faible pour un NOM (0,45), mais assez pour regrouper des anonymes
    assert named is False and len(person_ids(env.db)) == 2                             # visage anonyme séparé : jamais de nom annoncé à tort
    assert env.db.one("SELECT name FROM persons WHERE id = 2")["name"] is None
    eid, n, named = seen(env, vec(99))
    assert named is False and len(person_ids(env.db)) == 3


def test_ambiguite_entre_deux_personnes_nommees_pas_de_nom(env):
    a = vec(1)
    b = near(a, 0.30, 2)                                                                # deux personnes distinctes (< 0,40) …
    seen(env, a); seen(env, b)
    assert len(person_ids(env.db)) == 2
    for pid, n in ((1, "Marie"), (2, "Julie")):
        env.db.execute("UPDATE persons SET name = ?, updated_at = ? WHERE id = ?", (n, to_db(NOW + timedelta(seconds=pid)), pid))
    mid = fc._norm(a + b)                                                               # … et un visage à mi-chemin des deux (ressemble autant à l'une qu'à l'autre)
    eid, n, named = seen(env, mid)
    assert named is False                                                               # écart < 0,05 : on n'annonce ni l'une ni l'autre


def test_qualite_minimale_petit_visage_flou_peu_sur(env):
    eid = env.event()
    env.eng.next = [face(vec(1), sharp=3.0)]
    assert env.f.analyse(b"x", 1, eid)[0] == 0 and person_ids(env.db) == []             # image floue : ignorée (taille et confiance sont filtrées par le moteur réel, voir l'essai avec les vrais modèles)


def test_echantillons_bornes_aux_12_meilleurs_et_vignettes_supprimees(env):
    a = vec(1)
    for i in range(16):
        seen(env, near(a, 0.85, 100 + i), size=60 + i * 10)                            # qualité croissante
    rows = env.db.query("SELECT id, path, quality FROM face_samples WHERE person_id = 1")
    assert len(rows) == fc.MAX_SAMPLES
    files = sorted(p.name for p in (env.root / "faces" / "p1").iterdir())
    assert len(files) == fc.MAX_SAMPLES and all((env.root / r["path"]).is_file() for r in rows)    # pas de vignette orpheline
    assert min(r["quality"] for r in rows) > 0.2


def test_un_passage_par_evenement_et_comptage_du_jour_en_heure_locale(env):
    a = vec(1)
    eid = env.event()
    env.eng.next = [face(a), face(a)]                                                   # deux détections du même visage sur la même image
    env.f.analyse(b"x", 1, eid)
    assert env.db.one("SELECT COUNT(*) AS n FROM face_sightings")["n"] == 1
    env.f.analyse(b"x", 1, eid) if False else None
    env.eng.next = [face(a)]
    env.f.analyse(b"x", 1, eid)                                                         # 2e image du même événement : pas de doublon
    assert env.db.one("SELECT COUNT(*) AS n FROM face_sightings")["n"] == 1
    for k in range(2):
        seen(env, a)
    assert env.f.counts(1) == {"total": 3, "today": 3}
    env.t[0] += 3600 * 2                                                                # 00 h 30 le lendemain à Paris : nouveau jour LOCAL
    seen(env, a)
    assert env.f.counts(1) == {"total": 4, "today": 1}


def test_masques_de_confidentialite_appliques_avant_analyse(env):
    captured = {}
    class Spy(FakeEngine):
        def decode(self, jpeg):
            return np.full((100, 100, 3), 255, np.uint8)
        def faces(self, img):
            captured["img"] = img.copy()
            return []
    env.f.engine = Spy()
    env.f.regions = lambda cam: ([], [(0.0, 0.0, 0.5, 1.0)])                           # moitié gauche masquée
    env.f.analyse(b"x", 1, env.event())
    img = captured["img"]
    assert img[:, :50].max() == 0 and img[:, 50:].min() == 255


def test_fusion_scission_suppression(env):
    a, b = vec(1), vec(2)
    e1, *_ = seen(env, a); e2, *_ = seen(env, b); e3, *_ = seen(env, near(b, 0.9, 3))
    assert person_ids(env.db) == [1, 2]
    env.f.merge(2, 1)                                                                   # « c'est la même personne »
    assert person_ids(env.db) == [1]
    assert env.db.one("SELECT COUNT(*) AS n FROM face_sightings WHERE person_id = 1")["n"] == 3
    assert env.db.one("SELECT COUNT(*) AS n FROM face_samples WHERE person_id = 1")["n"] == 3
    assert all((env.root / r["path"]).is_file() for r in env.db.query("SELECT path FROM face_samples")) and not (env.root / "faces" / "p2").exists()
    assert env.f.merge(1, 1) is False and env.f.merge(1, 99) is False
    sid = env.db.one("SELECT id FROM face_samples WHERE event_id = ?", (e2,))["id"]
    new = env.f.split(sid)                                                              # « ce n'est pas cette personne »
    assert new and new != 1 and env.db.one("SELECT person_id FROM face_sightings WHERE event_id = ?", (e2,))["person_id"] == new
    assert env.db.one("SELECT person_id FROM face_samples WHERE id = ?", (sid,))["person_id"] == new
    env.f.delete_person(new)
    assert env.db.one("SELECT COUNT(*) AS n FROM face_samples WHERE person_id = ?", (new,))["n"] == 0 and not (env.root / "faces" / f"p{new}").exists()
    assert env.db.one("SELECT COUNT(*) AS n FROM face_sightings WHERE person_id = ?", (new,))["n"] == 0


def test_fusion_dans_une_personne_nommee_conserve_le_nom(env):
    seen(env, vec(1)); seen(env, vec(2))
    env.db.execute("UPDATE persons SET name = 'Marie', updated_at = ? WHERE id = 1", (to_db(NOW),))
    env.f.merge(2, 1)
    assert env.db.one("SELECT name FROM persons WHERE id = 1")["name"] == "Marie"


def test_conservation_les_inconnus_disparaissent_les_nommes_restent(env):
    seen(env, vec(1)); seen(env, vec(2)); seen(env, vec(3))
    env.db.execute("UPDATE persons SET name = 'Marie' WHERE id = 1")
    env.t[0] += 86400 * 6
    assert env.f.purge()["persons"] == 0                                                # 6 jours : encore là
    seen(env, vec(3))                                                                   # la personne 3 revient : son compteur de 7 jours repart
    env.t[0] += 86400 * 2
    assert env.f.purge()["persons"] == 1                                                # la personne 2 (jamais revue, jamais nommée) disparaît
    assert person_ids(env.db) == [1, 3]
    assert not (env.root / "faces" / "p2").exists() and (env.root / "faces" / "p1").exists()
    assert env.db.one("SELECT COUNT(*) AS n FROM face_sightings WHERE person_id = 2")["n"] == 0
    env.t[0] += 86400 * 400
    env.f.purge()
    assert person_ids(env.db) == [1] and env.db.one("SELECT COUNT(*) AS n FROM face_sightings")["n"] == 0     # nommée gardée, passages de plus d'un an supprimés


def test_tout_effacer(env):
    seen(env, vec(1)); seen(env, vec(2))
    assert env.f.delete_all() == 2
    assert person_ids(env.db) == [] and not any((env.root / "faces").iterdir())
    for t in ("face_samples", "face_sightings"):
        assert env.db.one(f"SELECT COUNT(*) AS n FROM {t}")["n"] == 0


def test_etat_de_l_evenement_et_reprises(env):
    a = vec(1)
    eid = env.event()
    env.db.execute("UPDATE events SET faces_status = 'pending' WHERE id = ?", (eid,))
    env.eng.next = []
    job = fc.Job(NOW.timestamp(), 0, eid, 1, NOW.timestamp())
    for i in range(len(fc.ATTEMPTS)):                                                   # aucun visage sur aucune image : « none » après la dernière
        env.f.step(job)
        assert env.db.one("SELECT faces_status FROM events WHERE id = ?", (eid,))["faces_status"] == ("none" if i == len(fc.ATTEMPTS) - 1 else "pending")
    eid2 = env.event()
    env.db.execute("UPDATE events SET faces_status = 'pending' WHERE id = ?", (eid2,))
    env.eng.next = [face(a)]
    env.f.step(fc.Job(NOW.timestamp(), 1, eid2, 1, NOW.timestamp()))                    # un visage trouvé mais anonyme : on réessaie encore (meilleure image possible)
    assert env.db.one("SELECT faces_status FROM events WHERE id = ?", (eid2,))["faces_status"] == "pending"
    env.db.execute("UPDATE persons SET name = 'Marie', updated_at = ? WHERE id = 1", (to_db(NOW + timedelta(seconds=5)),))
    eid3 = env.event()
    env.db.execute("UPDATE events SET faces_status = 'pending' WHERE id = ?", (eid3,))
    env.eng.next = [face(near(a, 0.9, 8))]
    env.f.step(fc.Job(NOW.timestamp(), 2, eid3, 1, NOW.timestamp()))                    # personne nommée reconnue : état final immédiat (la notification n'attend pas)
    assert env.db.one("SELECT faces_status FROM events WHERE id = ?", (eid3,))["faces_status"] == "done"


def test_file_pleine_et_camera_non_autorisee_ne_bloquent_jamais(env):
    for i in range(fc.QUEUE_MAX + 5):
        env.f.submit(1000 + i, 1, NOW.timestamp())
    assert len(env.f.heap) == fc.QUEUE_MAX and env.f.stats["dropped"] == 5
    n0 = len(env.f.heap)
    env.f.submit(5, 3, NOW.timestamp())                                                 # caméra 3 : pas activée
    assert len(env.f.heap) == n0


def test_erreur_du_moteur_n_empeche_pas_l_evenement(env):
    class Boom(FakeEngine):
        def faces(self, img):
            raise RuntimeError("modèle corrompu")
    env.f.engine = Boom()
    eid = env.event()
    env.db.execute("UPDATE events SET faces_status = 'pending' WHERE id = ?", (eid,))
    env.f.submit(eid, 1, time.time() - 10)
    with env.f.cv:
        job = env.f.heap[0]
    try:
        env.f.step(job)
    except RuntimeError:
        pass
    # le fil de travail attrape l'erreur et passe l'événement en « skipped » (testé via _run ci-dessous)
    env.f.stop_evt.clear()
    env.f.heap.clear()
    env.f.clock = time.time
    env.f.submit(eid, 1, time.time() - 10)
    th = __import__("threading").Thread(target=env.f._run, daemon=True); th.start()
    end = time.time() + 5
    while time.time() < end and env.db.one("SELECT faces_status FROM events WHERE id = ?", (eid,))["faces_status"] != "skipped":
        time.sleep(0.1)
    env.f.shutdown()
    assert env.db.one("SELECT faces_status FROM events WHERE id = ?", (eid,))["faces_status"] == "skipped" and env.f.stats["errors"] >= 1


MODELS = Path(os.environ.get("NVR_FACE_MODELS", "/tmp/claude-0/s/611299772783/scratchpad/faces"))


@pytest.mark.skipif(not (MODELS / "yunet.onnx").exists() or not (MODELS / "lena.jpg").exists(), reason="modèles ou image d'essai absents")
def test_vrais_modeles_detection_et_reconnaissance(tmp_path):
    import cv2
    d = tmp_path / "m"; d.mkdir()
    (d / "face_detection_yunet_2023mar.onnx").symlink_to(MODELS / "yunet.onnx"); (d / "face_recognition_sface_2021dec.onnx").symlink_to(MODELS / "sface.onnx")
    eng = fc.CvEngine(str(d))
    img = cv2.imread(str(MODELS / "lena.jpg"))
    faces = eng.faces(img)
    assert len(faces) == 1 and faces[0].emb.shape == (128,) and abs(float(np.linalg.norm(faces[0].emb)) - 1) < 1e-4 and faces[0].thumb[:2] == b"\xff\xd8"
    dim = cv2.convertScaleAbs(cv2.resize(img, None, fx=0.7, fy=0.7), alpha=0.8, beta=-10)
    f2 = eng.faces(dim)
    assert len(f2) == 1 and float(faces[0].emb @ f2[0].emb) > fc.SIM_NAMED + 0.2                       # même visage, autre échelle et luminosité : bien au-dessus du seuil de nom
    assert eng.faces(np.zeros((300, 300, 3), np.uint8)) == []                                          # image sans visage
    petit = cv2.resize(img, None, fx=0.12, fy=0.12)
    assert eng.faces(petit) == []                                                                       # visage trop petit pour être fiable : ignoré
    flou = cv2.GaussianBlur(img, (0, 0), 25)
    assert all(f.sharp < 200 for f in eng.faces(flou))


def test_conservation_s_applique_meme_fonction_eteinte(db, tmp_path):
    """La suppression des inconnus au bout de N jours ne dépend pas de l'interrupteur : couper la fonction ne fige pas des données biométriques."""
    (tmp_path / "faces").mkdir()
    t = [NOW.timestamp()]
    f = fc.Faces(db, str(tmp_path), FakeEngine(), clock=lambda: t[0])
    f.configure(False, set(), 7)
    f.stop_evt.set()
    pid = f._new_person(vec(1))
    db.execute("UPDATE persons SET last_seen_at = ? WHERE id = ?", (to_db(NOW - timedelta(days=8)), pid))
    assert f.purge()["persons"] == 1 and db.one("SELECT COUNT(*) AS n FROM persons")["n"] == 0


def test_api_visages_fusion_scission_suppression(db, tmp_path, monkeypatch):
    import json
    from nvr_core.api import Config, Service
    rt = tmp_path / "runtime.json"; rt.write_text(json.dumps({"scan_subnets": ["192.168.1.0/24"]}))
    monkeypatch.setenv("NVR_RUNTIME_JSON", str(rt)); monkeypatch.setenv("NVR_STORAGE_ROOT", str(tmp_path / "v")); monkeypatch.setenv("NVR_REQUIRE_MOUNT", "0"); monkeypatch.setenv("NVR_FACE_MODELS", "/nonexistent")
    (tmp_path / "v" / "faces").mkdir(parents=True)
    s = Service(Config(), db=db)
    assert s.faces and s.faces.engine is None                                         # modèles absents : fonction éteinte, le service démarre quand même
    assert s.dispatch("GET", "/faces/status", {})[1]["engine"] is False
    a, b = s.faces._new_person(vec(1)), s.faces._new_person(vec(2))
    assert s.dispatch("POST", "/faces/merge", {"from": b, "into": a})[1]["ok"] is True
    assert s.dispatch("POST", "/faces/merge", {"from": 999, "into": a})[1]["ok"] is False
    assert s.dispatch("POST", "/faces/merge", {"from": "x", "into": a})[0] == 400
    assert s.dispatch("POST", "/faces/delete", {"person_id": a})[1]["ok"] is True
    assert db.one("SELECT COUNT(*) AS n FROM persons")["n"] == 0
    s.faces._new_person(vec(3)); s.faces._new_person(vec(4))
    assert s.dispatch("POST", "/faces/delete-all", {})[1]["deleted"] == 2
    assert s.dispatch("POST", "/faces/inconnu", {})[0] == 404
    s.faces.shutdown()
