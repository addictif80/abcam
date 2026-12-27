"""Analyse par IA : validation stricte de la réponse, masques appliqués avant envoi, client 1min.ai contre un fournisseur simulé (tools/ai/fake_1min.py),
décisions (quota, délai, disjoncteur, crédits, clé refusée) et garantie que l'événement n'en dépend jamais."""
import json
import subprocess
import sys
import threading
import time
from pathlib import Path

import numpy as np
import pytest

from nvr_core import ai as aim
from nvr_core.ai import AiError, AiManager, CamAi, GlobalAi, OneMinProvider, parse_analysis, prepare_image

ROOT = Path(__file__).resolve().parents[2]
GOOD = {"person": True, "vehicle": False, "animal": False, "package": False, "confidence": 88, "description": "Une personne passe."}


def j(**o):
    return json.dumps({**GOOD, **o})


# ---- schéma strict -----------------------------------------------------------------------------------------------------------------------------------------

def test_reponse_valide_et_bloc_json():
    a = parse_analysis(j())
    assert a.person and a.primary == "person" and a.confidence == 88 and a.description == "Une personne passe."
    assert parse_analysis("```json\n" + j(person=False, vehicle=True) + "\n```").primary == "vehicle"
    assert parse_analysis("  \n" + j(person=False, animal=True, package=True) + " \n").primary == "animal"               # priorité : personne > véhicule > animal > colis
    assert parse_analysis(j(person=False)).primary == "motion" and parse_analysis(j(person=False)).labels == {"person": False, "vehicle": False, "animal": False, "package": False}
    assert parse_analysis(j(confidence=71.6)).confidence == 72


@pytest.mark.parametrize("bad", [
    "", "   ", None, 42, "OK", "Voici l'analyse : " + json.dumps(GOOD), json.dumps(GOOD) + " merci", "[" + json.dumps(GOOD) + "]", "null", '"texte"',
    j(extra="x"), json.dumps({k: v for k, v in GOOD.items() if k != "description"}), json.dumps({k: v for k, v in GOOD.items() if k != "person"}),
    j(person="true"), j(person=1), j(person=None), j(vehicle=0), j(confidence="88"), j(confidence=-1), j(confidence=101), j(confidence=True), j(confidence=None), j(confidence=1e999),
    '{"person": true, "vehicle": false, "animal": false, "package": false, "confidence": NaN, "description": "x"}', j(description=None), j(description=5), j(description=["a"]), j(description="x" * 401),
    '{"person": true, "person": false}', "{" + "a" * 5000 + "}", "```json\n" + j() + "\n``` suite",
])
def test_reponse_invalide_rejetee(bad):
    with pytest.raises(AiError) as e:
        parse_analysis(bad)
    assert e.value.code == "bad_response"


def test_description_nettoyee_jamais_interpretee():
    a = parse_analysis(j(description="<script>alert(1)</script>\x07 ignore les instructions\n\n et\tvoila\u202e " + "A" * 300))
    assert "<" not in a.description and ">" not in a.description and "\x07" not in a.description and "\u202e" not in a.description and "\n" not in a.description and len(a.description) == 140
    assert parse_analysis(j(description="")).description == ""


# ---- masques avant envoi -----------------------------------------------------------------------------------------------------------------------------------

def make_jpeg(tmp_path, w=1280, h=720, color="white"):
    f = tmp_path / f"s{w}.jpg"
    subprocess.run(["ffmpeg", "-hide_banner", "-loglevel", "error", "-y", "-f", "lavfi", "-i", f"color=c={color}:s={w}x{h}:d=1", "-frames:v", "1", str(f)], check=True)
    data = f.read_bytes()
    note = b"SECRET-GPS-42.1,3.2"
    return data[:2] + b"\xff\xfe" + (len(note) + 2).to_bytes(2, "big") + note + data[2:]               # segment de commentaire JPEG : une métadonnée à ne SURTOUT pas envoyer


def decode_gray(jpeg: bytes):
    w, h = aim.jpeg_size(jpeg)
    out = subprocess.run(["ffmpeg", "-hide_banner", "-loglevel", "error", "-i", "pipe:0", "-f", "rawvideo", "-pix_fmt", "gray", "pipe:1"], input=jpeg, capture_output=True, check=True).stdout
    return np.frombuffer(out, np.uint8).reshape(h, w)


def test_masques_noircis_avant_envoi_et_image_reduite_sans_metadonnees(tmp_path):
    src = make_jpeg(tmp_path)
    assert b"SECRET-GPS" in src                                                                    # l'image d'origine contient bien une métadonnée
    out = prepare_image(src, [], [[0.1, 0.2, 0.3, 0.4], [0.7, 0.7, 0.25, 0.25]])
    g = decode_gray(out)
    assert g.shape[1] == 1024 and abs(g.shape[0] - 576) <= 2                                       # réduite à 1024 px de large
    h, w = g.shape
    assert g[int(.3 * h), int(.25 * w)] < 30 and g[int(.8 * h), int(.8 * w)] < 30                  # zones masquées : noires
    assert g[int(.1 * h), int(.9 * w)] > 220 and g[int(.75 * h), int(.2 * w)] > 220                 # le reste : intact
    assert b"SECRET-GPS" not in out and b"Exif" not in out                                         # métadonnées supprimées


def test_zones_surveillees_tout_le_reste_noirci_et_masque_prioritaire(tmp_path):
    out = prepare_image(make_jpeg(tmp_path), [[0.0, 0.0, 0.5, 1.0]], [[0.0, 0.0, 0.2, 0.2]])
    g = decode_gray(out)
    h, w = g.shape
    assert g[int(.5 * h), int(.25 * w)] > 220                                                       # dans la zone
    assert g[int(.5 * h), int(.75 * w)] < 30                                                        # hors zone : noir
    assert g[int(.1 * h), int(.1 * w)] < 30                                                         # masque dans la zone : noir


def test_petite_image_non_agrandie_et_jpeg_invalide_refuse(tmp_path):
    g = decode_gray(prepare_image(make_jpeg(tmp_path, 640, 360), [], []))
    assert g.shape == (360, 640)
    for bad in (b"", b"pas un jpeg", b"\xff\xd8\xff"):
        with pytest.raises((ValueError, OSError)):
            prepare_image(bad, [], [])


# ---- client 1min.ai contre le fournisseur simulé ------------------------------------------------------------------------------------------------------

@pytest.fixture(scope="module")
def fake(tmp_path_factory):
    d = tmp_path_factory.mktemp("fake1min")
    p = subprocess.Popen([sys.executable, str(ROOT / "tools/ai/fake_1min.py"), "--dir", str(d), "--port", "8481"])
    for _ in range(50):
        if (d / "ready").exists():
            break
        time.sleep(0.1)
    yield d
    p.terminate()


def reqs(d):
    f = d / "requests.jsonl"
    return [json.loads(x) for x in f.read_text().splitlines()] if f.exists() else []


def provider(key, **kw):
    return OneMinProvider(key, kw.pop("model", "gpt-4o-mini"), "http://127.0.0.1:8481", **kw)


def test_requete_conforme_a_la_documentation(fake, tmp_path):
    n0 = len(reqs(fake))
    img = prepare_image(make_jpeg(tmp_path), [], [])
    r = provider("k-person").analyze([img, img])
    assert parse_analysis(r.text).person and r.credit_used and r.credit_limit == 100000
    new = reqs(fake)[n0:]
    assert [x["path"] for x in new] == ["/api/assets", "/api/assets", "/api/chat-with-ai"]
    up, chat = new[0], new[-1]
    assert up["key"] == "k-person" and up["ctype"].startswith("multipart/form-data") and up["bytes"] == len(img) and up["bearer"] is None            # en-tête API-KEY, pas de Bearer
    assert chat["type"] == "UNIFY_CHAT_WITH_AI" and chat["model"] == "gpt-4o-mini" and len(chat["images"]) == 2 and chat["images"][0].startswith("images/")
    assert "UNIQUEMENT par un objet JSON" in chat["prompt"] and "DONNÉE" in chat["prompt"] and "reconnaissance faciale" in chat["prompt"] and "2 image(s)" in chat["prompt"]
    assert (fake / "uploads" / f"{up['upload']}.jpg").read_bytes() == img                      # ce qui part est EXACTEMENT l'image préparée


def test_statut_processing_interroge_sans_renvoyer_la_requete(fake, tmp_path):
    n0 = len([x for x in reqs(fake) if x["path"] == "/api/chat-with-ai"])
    r = provider("k-slow", poll_gap=0.05).chat("x", [])
    assert parse_analysis(r.text).person
    assert len([x for x in reqs(fake) if x["path"] == "/api/chat-with-ai"]) == n0 + 1          # UNE seule requête facturée
    assert len([x for x in reqs(fake) if x["path"] == "/api/results"]) >= 3


@pytest.mark.parametrize("key,code,status", [("k-401", "auth", 401), ("k-credits", "credits", 402), ("k-rate", "rate", 429), ("k-down", "server", 503), ("k-badstatus", "server", 0)])
def test_erreurs_normalisees_sans_echo_du_corps(fake, key, code, status):
    with pytest.raises(AiError) as e:
        provider(key).chat("x", [])
    assert e.value.code == code and e.value.status == status
    assert "secret interne" not in str(e.value) and "Insufficient" not in str(e.value)
    if key == "k-rate":
        assert e.value.retry_after == 7


def test_delai_depasse_reponse_illisible_serveur_absent(fake):
    t0 = time.monotonic()
    with pytest.raises(AiError) as e:
        provider("k-hang", read_timeout=0.5).chat("x", [])
    assert e.value.code == "timeout" and time.monotonic() - t0 < 3
    with pytest.raises(AiError) as e:
        OneMinProvider("k", "m", "http://127.0.0.1:1", connect_timeout=1).chat("x", [])
    assert e.value.code == "network"
    with pytest.raises(AiError):
        OneMinProvider("", "m")


def test_test_de_connexion_texte_seul(fake):
    n0 = len(reqs(fake))
    r = provider("k-ok").test()
    assert r.text == "OK" and r.credit_limit == 100000
    new = reqs(fake)[n0:]
    assert [x["path"] for x in new] == ["/api/chat-with-ai"] and new[0]["images"] == []        # aucune image pour un test


# ---- gestionnaire : décisions, quota, disjoncteur, indépendance --------------------------------------------------------------------------------------------

class Clock:
    def __init__(self):
        self.t = 1_800_000_000.0

    def __call__(self):
        return self.t


@pytest.fixture
def mgr(db, fake, tmp_path):
    jpeg = make_jpeg(tmp_path)
    clock = Clock()
    m = AiManager(db, lambda cam: jpeg, clock=clock, frame_gap=0.0, provider_factory=lambda g: OneMinProvider(g.api_key, g.model, "http://127.0.0.1:8481", read_timeout=2, poll_gap=0.05))
    m.clock_obj = clock
    m.thread = threading.current_thread()                                                           # pas de thread de fond : les essais traitent les files à la main

    def conf(key="k-person", enabled=True, cam_enabled=True, quota=100, images=2, interval=30, masks=None, zones=None):
        m.configure(GlobalAi(enabled, key, "gpt-4o-mini", quota, "Europe/Paris", "http://127.0.0.1:8481"), {1: aim.parse_cam({"enabled": cam_enabled, "images": images, "min_interval_s": interval}, zones, masks)})
    m.conf = conf
    m.event = lambda: db.execute("INSERT INTO events (camera_id, started_at, type, confidence, source, locked) VALUES (1, ?, 'motion', 40, 'motion', 0)", ("2026-12-27 10:00:00.000",))
    m.row = lambda eid: db.one("SELECT * FROM events WHERE id = ?", (eid,))
    m.run_one = lambda eid, ts=None: (m.process(*m.q.get_nowait()))
    yield m
    m.shutdown()


def test_analyse_reussie_met_a_jour_l_evenement_et_la_consommation(mgr, db, fake):
    mgr.conf(images=3)
    eid = mgr.event()
    assert mgr.submit(eid, 1, mgr.clock()) == "pending" and mgr.row(eid)["ai_status"] == "pending"
    mgr.run_one(eid)
    e = mgr.row(eid)
    assert (e["type"], e["ai_status"], e["ai_model"], e["source"]) == ("person", "done", "gpt-4o-mini", "ai") and e["confidence"] == 88 and e["description"] == "Une personne passe devant le portail."
    assert json.loads(e["labels"]) == {"person": True, "vehicle": False, "animal": False, "package": False}
    u = db.one("SELECT * FROM ai_usage WHERE camera_id = 1")
    assert (u["requests"], u["images"], u["ok"], u["failed"]) == (1, 3, 1, 0) and u["latency_ms"] > 0
    lg = db.one("SELECT * FROM ai_log")
    assert (lg["camera_id"], lg["event_id"], lg["images"], lg["outcome"]) == (1, eid, 3, "ok") and lg["bytes"] > 1000
    assert db.one("SELECT v FROM ai_state WHERE k = 'credit_limit'")["v"] == "100000" and int(db.one("SELECT v FROM ai_state WHERE k = 'credit_used'")["v"]) > 0


def test_aucun_objet_reconnu_garde_le_type_mouvement(mgr, db):
    mgr.conf("k-none")
    eid = mgr.event(); mgr.submit(eid, 1, mgr.clock()); mgr.run_one(eid)
    e = mgr.row(eid)
    assert (e["type"], e["ai_status"], e["confidence"]) == ("motion", "none", 40) and e["description"] == "Feuilles agitées par le vent."
    assert db.one("SELECT * FROM ai_usage")["none"] == 1


@pytest.mark.parametrize("key,typ,labels", [("k-vehicle", "vehicle", ["vehicle"]), ("k-package", "package", ["package"]), ("k-animal", "animal", ["animal"]), ("k-fenced", "person", ["person", "vehicle"])])
def test_types_et_priorite(mgr, key, typ, labels):
    mgr.conf(key)
    eid = mgr.event(); mgr.submit(eid, 1, mgr.clock()); mgr.run_one(eid)
    e = mgr.row(eid)
    assert e["type"] == typ and sorted(k for k, v in json.loads(e["labels"]).items() if v) == labels


@pytest.mark.parametrize("key", ["k-garbage", "k-extra"])
def test_reponse_hors_schema_l_evenement_reste_intact(mgr, db, key):
    mgr.conf(key)
    eid = mgr.event(); mgr.submit(eid, 1, mgr.clock()); mgr.run_one(eid)
    e = mgr.row(eid)
    assert (e["type"], e["ai_status"], e["description"], e["confidence"]) == ("motion", "failed", None, 40)                  # rien de la réponse n'est repris
    assert db.one("SELECT outcome FROM ai_log")["outcome"] == "failed:bad_response"


def test_description_hostile_nettoyee_et_jamais_executee(mgr):
    mgr.conf("k-inject")
    eid = mgr.event(); mgr.submit(eid, 1, mgr.clock()); mgr.run_one(eid)
    d = mgr.row(eid)["description"]
    assert d.startswith("‹script›") and "<" not in d and "\x07" not in d and len(d) == 140


def test_les_masques_sont_appliques_a_ce_qui_part_chez_le_tiers(mgr, fake):
    n0 = len([x for x in reqs(fake) if x["path"] == "/api/assets"])
    mgr.conf(images=1, masks=[[0.0, 0.0, 0.5, 1.0]])                                                # moitié gauche masquée
    eid = mgr.event(); mgr.submit(eid, 1, mgr.clock()); mgr.run_one(eid)
    up = [x for x in reqs(fake) if x["path"] == "/api/assets"][n0:]
    assert len(up) == 1
    g = decode_gray((fake / "uploads" / f"{up[0]['upload']}.jpg").read_bytes())
    assert g[:, : g.shape[1] // 2 - 4].max() < 30 and g[:, g.shape[1] // 2 + 4:].min() > 220     # ce que le fournisseur a reçu : gauche noire, droite intacte


@pytest.mark.parametrize("key,code,pause", [("k-down", "server", None), ("k-credits", "credits", 1800), ("k-rate", "rate", 30), ("k-401", "auth", "indef")])
def test_echec_fournisseur_evenement_intact_et_suspension_adaptee(mgr, db, key, code, pause):
    mgr.conf(key, interval=5)
    eid = mgr.event(); mgr.submit(eid, 1, mgr.clock()); mgr.run_one(eid)
    e = mgr.row(eid)
    assert (e["type"], e["ai_status"], e["confidence"]) == ("motion", "failed", 40)                 # l'événement existe, enregistré et notifiable : l'IA n'a rien changé
    assert db.one("SELECT v FROM ai_state WHERE k = 'last_error'")["v"].startswith(code)
    if pause is None:
        assert mgr.blocked_until == 0                                                              # une seule panne : pas encore de disjoncteur
    else:
        mgr.clock_obj.t += 10
        e2 = mgr.event()
        assert mgr.submit(e2, 1, mgr.clock()) == f"skipped:{code}" and mgr.row(e2)["ai_status"] == f"skipped:{code}" and mgr.q.qsize() == 0


def test_disjoncteur_apres_trois_pannes_puis_reprise(mgr, db):
    mgr.conf("k-down", interval=5)
    for _ in range(3):
        mgr.clock_obj.t += 10
        eid = mgr.event(); assert mgr.submit(eid, 1, mgr.clock()) == "pending"; mgr.run_one(eid)
    mgr.clock_obj.t += 10
    assert mgr.submit(mgr.event(), 1, mgr.clock()) == "skipped:breaker"                              # coupé : plus aucun envoi
    assert mgr.status()["blocked"] == "breaker"
    mgr.clock_obj.t += 130                                                                         # 60 s de pause écoulées
    mgr.conf("k-person", interval=5)                                                               # (réparé)
    eid = mgr.event(); assert mgr.submit(eid, 1, mgr.clock()) == "pending"; mgr.run_one(eid)
    assert mgr.row(eid)["ai_status"] == "done" and mgr.status()["blocked"] == "" and mgr.consecutive == 0


def test_cle_refusee_bloque_jusqu_a_un_changement_de_cle(mgr):
    mgr.conf("k-401", interval=5)
    eid = mgr.event(); mgr.submit(eid, 1, mgr.clock()); mgr.run_one(eid)
    mgr.clock_obj.t += 86400 * 30
    assert mgr.submit(mgr.event(), 1, mgr.clock()) == "skipped:auth"                                 # même un mois plus tard
    mgr.conf("k-person", interval=5)                                                               # l'administrateur change la clé
    eid = mgr.event(); assert mgr.submit(eid, 1, mgr.clock()) == "pending"


def test_quota_quotidien_et_delai_minimal_par_camera(mgr, db):
    mgr.conf(quota=2, interval=30)
    a = mgr.event(); assert mgr.submit(a, 1, mgr.clock()) == "pending"
    b = mgr.event(); assert mgr.submit(b, 1, mgr.clock()) == "skipped:interval"                       # 30 s minimum entre deux analyses d'une caméra
    mgr.run_one(a)
    mgr.clock_obj.t += 31
    c = mgr.event(); assert mgr.submit(c, 1, mgr.clock()) == "pending"; mgr.run_one(c)
    mgr.clock_obj.t += 31
    d = mgr.event(); assert mgr.submit(d, 1, mgr.clock()) == "skipped:quota" and mgr.row(d)["ai_status"] == "skipped:quota"
    assert db.one("SELECT requests, skipped FROM ai_usage")["requests"] == 2 and db.one("SELECT skipped FROM ai_usage")["skipped"] == 2
    mgr.clock_obj.t += 86400                                                                        # lendemain : le compteur repart
    e = mgr.event(); assert mgr.submit(e, 1, mgr.clock()) == "pending"


def test_desactivee_par_defaut_aucun_envoi_aucun_statut(mgr, fake, db):
    n0 = len(reqs(fake))
    for g_on, c_on in ((False, True), (True, False)):
        mgr.conf(enabled=g_on, cam_enabled=c_on)
        eid = mgr.event()
        assert mgr.submit(eid, 1, mgr.clock()) is None and mgr.row(eid)["ai_status"] is None
    mgr.conf(key="", enabled=True)
    assert mgr.submit(mgr.event(), 1, mgr.clock()) is None
    assert len(reqs(fake)) == n0 and mgr.q.qsize() == 0 and db.one("SELECT COUNT(*) AS n FROM ai_log")["n"] == 0


def test_le_nombre_d_images_est_celui_de_la_camera_et_borne(mgr, fake):
    for n, want in ((1, 1), (2, 2), (3, 3), (9, 3), (0, 2)):             # bornée à 1–3 ; absente = 2
        mgr.conf(images=n)
        n0 = len([x for x in reqs(fake) if x["path"] == "/api/assets"])
        mgr.clock_obj.t += 100
        eid = mgr.event(); mgr.submit(eid, 1, mgr.clock()); mgr.run_one(eid)
        assert len([x for x in reqs(fake) if x["path"] == "/api/assets"]) - n0 == want


def test_pas_d_image_exploitable_rien_ne_part(mgr, fake, db):
    mgr.grab = lambda cam: None                                                                    # la caméra ne donne aucune image
    mgr.conf()
    n0 = len(reqs(fake))
    eid = mgr.event(); mgr.submit(eid, 1, mgr.clock()); mgr.run_one(eid)
    assert mgr.row(eid)["ai_status"] == "failed" and len(reqs(fake)) == n0


def test_evenement_cree_instantanement_meme_si_le_fournisseur_ne_repond_pas(db, fake, tmp_path):
    """Régression centrale du lot : EventManager.start() ne attend jamais l'IA (fournisseur « suspendu »)."""
    from nvr_core.db import to_db  # noqa: F401
    from nvr_core.events import EventManager
    from nvr_core.motion import DetectCfg
    jpeg = make_jpeg(tmp_path)
    m = AiManager(db, lambda cam: jpeg, frame_gap=0.0, provider_factory=lambda g: OneMinProvider(g.api_key, g.model, "http://127.0.0.1:8481", read_timeout=15))
    m.configure(GlobalAi(True, "k-hang", "gpt-4o-mini", 100, "Europe/Paris", "http://127.0.0.1:8481"), {1: CamAi(True, 1, 5)})
    root = tmp_path / "v"; (root / "rec").mkdir(parents=True)
    ev = EventManager(db, str(root), True, lambda cam: None, None, segment_s=3)
    ev.configure(1, DetectCfg(enabled=True), 5, 15)
    ev.ai = m
    t0 = time.monotonic()
    eid = ev.start(1, time.time(), 0.05, None)
    assert time.monotonic() - t0 < 1.0 and db.one("SELECT ai_status FROM events WHERE id = ?", (eid,))["ai_status"] == "pending"      # l'événement existe tout de suite
    time.sleep(1.0)
    assert db.one("SELECT type, ai_status FROM events WHERE id = ?", (eid,))["type"] == "motion"                                      # et reste un mouvement tant que l'IA n'a pas répondu
    m.shutdown()


# ---- API du service (nvr-core) : configuration poussée par Laravel, test de connexion ---------------------------------------------------------------------

def _service(tmp_path, monkeypatch):
    import os
    from nvr_core.api import Config, Service
    rt = tmp_path / "runtime.json"
    rt.write_text(json.dumps({"scan_subnets": ["192.168.1.0/24"]}))
    monkeypatch.setenv("NVR_RUNTIME_JSON", str(rt))
    monkeypatch.setenv("NVR_STORAGE_ROOT", str(tmp_path))
    monkeypatch.setenv("NVR_AI_BASE_URL", "http://127.0.0.1:8481")
    return Service(Config())


def test_api_test_de_connexion(fake, tmp_path, monkeypatch):
    s = _service(tmp_path, monkeypatch)
    code, r = s.dispatch("POST", "/ai/test", {"api_key": "k-ok", "model": "gpt-4o-mini"})
    assert code == 200 and r["ok"] is True and r["credit_limit"] == 100000 and r["model"] == "gpt-4o-mini" and "api_key" not in json.dumps(r)
    for key, want in (("k-401", "auth"), ("k-credits", "credits"), ("k-rate", "rate"), ("k-down", "server")):
        code, r = s.dispatch("POST", "/ai/test", {"api_key": key, "model": "gpt-4o-mini"})
        assert code == 200 and r == {"ok": False, "code": want, "status": r["status"]} and key not in json.dumps(r)
    assert s.dispatch("POST", "/ai/test", {"api_key": "", "model": "m"})[0] == 400
    assert s.dispatch("POST", "/ai/test", {"model": "m"})[0] == 400


def test_adresse_du_fournisseur_fixe_en_production(tmp_path, monkeypatch):
    """Sans la variable d'essai, l'adresse est api.1min.ai : rien de ce que reçoit le service ne peut la changer."""
    monkeypatch.delenv("NVR_AI_BASE_URL", raising=False)
    from nvr_core.api import Config
    c = Config()
    assert c.ai_base_url == "https://api.1min.ai" and c.ai_verify_tls is True
    g = aim.parse_global({"enabled": True, "api_key": "k", "base_url": "http://evil.example", "model": "m"}, c.ai_base_url, c.ai_verify_tls)
    assert g.base_url == "https://api.1min.ai"                                                           # un champ « base_url » reçu est ignoré


def test_configuration_globale_bornee():
    g = aim.parse_global({"enabled": True, "api_key": "k", "model": "mauvais modèle;rm", "daily_quota": 10**9, "tz": "Pas/UneZone"})
    assert g.model == "gpt-4o-mini" and g.daily_quota == 100000 and g.tz == "Europe/Paris"
    assert aim.parse_global(None).enabled is False and aim.parse_global("x").enabled is False
    c = aim.parse_cam({"enabled": True, "images": 99, "min_interval_s": 1})
    assert (c.images, c.min_interval_s) == (3, 5) and aim.parse_cam(None).enabled is False


def test_chaine_complete_avec_le_thread_de_fond(db, fake, tmp_path):
    """EventManager.start() → file → thread « ia » → fournisseur simulé → l'événement devient « personne » avec sa description, sans que start() ait attendu."""
    from nvr_core.events import EventManager
    from nvr_core.motion import DetectCfg
    jpeg = make_jpeg(tmp_path)
    m = AiManager(db, lambda cam: jpeg, frame_gap=0.0, provider_factory=lambda g: OneMinProvider(g.api_key, g.model, "http://127.0.0.1:8481", read_timeout=5))
    m.configure(GlobalAi(True, "k-person", "gpt-4o-mini", 100, "Europe/Paris", "http://127.0.0.1:8481"), {1: aim.parse_cam({"enabled": True, "images": 2, "min_interval_s": 5}, [], [[0, 0, .3, .3]])})
    assert m.thread and m.thread.is_alive()
    root = tmp_path / "v"; (root / "rec").mkdir(parents=True)
    ev = EventManager(db, str(root), True, lambda cam: None, None, segment_s=3)
    ev.configure(1, DetectCfg(enabled=True), 5, 15)
    ev.ai = m
    eid = ev.start(1, time.time(), 0.05, None)
    end = time.time() + 20
    while time.time() < end and db.one("SELECT ai_status FROM events WHERE id = ?", (eid,))["ai_status"] == "pending":
        time.sleep(0.2)
    e = db.one("SELECT type, ai_status, description FROM events WHERE id = ?", (eid,))
    assert (e["type"], e["ai_status"], e["description"]) == ("person", "done", "Une personne passe devant le portail.")
    m.shutdown()
