import threading
from datetime import datetime
from zoneinfo import ZoneInfo

import pytest

from nvr_core.onvif import OnvifError
from nvr_core.patrol import PatrolRunner, Window, parse_plan, window_active

PARIS = ZoneInfo("Europe/Paris")


def ts(y, mo, d, h, mi=0, s=0):
    return datetime(y, mo, d, h, mi, s, tzinfo=PARIS).timestamp()


class FakeClient:
    def __init__(self):
        self.lock = threading.RLock()
        self.gotos, self.fail = [], False

    def goto_preset(self, token, speed=None):
        if self.fail:
            raise OnvifError("caméra injoignable")
        self.gotos.append((token, speed))


class FakeService:
    def __init__(self):
        self.client = FakeClient()
        self.last_manual = {}

    def _client(self, cid):
        return self.client if cid == 1 else None


class Clock:
    def __init__(self, t):
        self.t = t

    def __call__(self):
        return self.t


def plan(**kw):
    base = {"tz": "Europe/Paris", "rest_token": "rest", "resume_s": 60, "rest_after_s": 0,
            "patrols": [{"id": 1, "name": "Tour", "speed": 0.5, "steps": [{"token": "a", "dwell": 10}, {"token": "b", "dwell": 20}],
                         "windows": [{"days": [1, 2, 3, 4, 5, 6, 7], "start": "08:00", "end": "18:00"}]}]}
    base.update(kw)
    return base


def runner(raw, t):
    svc, clk = FakeService(), Clock(t)
    r = PatrolRunner(svc, clock=clk)
    r.set_plans({1: parse_plan(raw)})
    return svc, clk, r


# --- plages horaires -------------------------------------------------------------------------------------------------
def test_plage_de_jour_bornes():
    w = Window(frozenset({1}), *[__import__("datetime").time(h, m) for h, m in ((8, 0), (18, 0))])
    lundi = lambda h, m: datetime(2026, 12, 21, h, m, tzinfo=PARIS)        # lundi
    assert not window_active(w, lundi(7, 59)) and window_active(w, lundi(8, 0)) and window_active(w, lundi(17, 59)) and not window_active(w, lundi(18, 0))
    assert not window_active(w, datetime(2026, 12, 22, 12, 0, tzinfo=PARIS))   # mardi : jour non coché


def test_plage_de_nuit_a_cheval_sur_minuit():
    from datetime import time
    w = Window(frozenset({5}), time(22, 0), time(6, 0))                       # vendredi 22:00 → samedi 06:00
    assert window_active(w, datetime(2026, 12, 25, 23, 0, tzinfo=PARIS))      # vendredi soir
    assert window_active(w, datetime(2026, 12, 26, 5, 59, tzinfo=PARIS))      # samedi matin (appartient à la plage du vendredi)
    assert not window_active(w, datetime(2026, 12, 26, 6, 0, tzinfo=PARIS))
    assert not window_active(w, datetime(2026, 12, 25, 12, 0, tzinfo=PARIS))  # vendredi midi
    assert not window_active(w, datetime(2026, 12, 27, 5, 0, tzinfo=PARIS))   # dimanche matin : samedi non coché
    w2 = Window(frozenset({7}), time(22, 0), time(6, 0))                      # dimanche soir → lundi matin (passage de semaine)
    assert window_active(w2, datetime(2026, 12, 21, 3, 0, tzinfo=PARIS))


def test_heure_locale_et_changement_d_heure():
    # 29 mars 2026 : passage à l'heure d'été (02:00 → 03:00). La plage 08:00–18:00 reste 08:00–18:00 LOCALE.
    from datetime import time
    w = Window(frozenset(range(1, 8)), time(8, 0), time(18, 0))
    assert window_active(w, datetime(2026, 3, 29, 8, 0, tzinfo=PARIS)) and not window_active(w, datetime(2026, 3, 29, 7, 59, tzinfo=PARIS))


def test_plan_invalide_ignore_sans_exception():
    p = parse_plan({"patrols": [{"id": 1}, {"id": 2, "steps": [{"token": "a", "dwell": "x"}], "windows": []},
                                {"id": 3, "name": "ok", "steps": [{"token": "a", "dwell": 99999}], "windows": [{"days": [0, 8], "start": "08:00", "end": "09:00"}]},
                                {"id": 4, "name": "ok", "steps": [{"token": "a", "dwell": 5}], "windows": [{"days": [1], "start": "08:00", "end": "08:00"}]},
                                {"id": 5, "name": "bon", "steps": [{"token": "a", "dwell": 99999}], "windows": [{"days": [1], "start": "08:00", "end": "09:00"}]}],
                    "tz": "Pas/Un/Fuseau", "resume_s": 1, "speed": 9})
    assert [p_.id for p_ in p.patrols] == [5] and p.patrols[0].steps[0].dwell == 3600 and p.tz == "Europe/Paris" and p.resume_s == 5
    assert parse_plan(None).patrols == [] and parse_plan("x").patrols == []


# --- exécution ---------------------------------------------------------------------------------------------------------
def test_suite_de_positions_avec_durees_et_vitesse():
    svc, clk, r = runner(plan(), ts(2026, 12, 21, 9, 0, 0))
    r.tick()
    assert svc.client.gotos == [("a", 0.5)]
    clk.t += 13; r.tick()                     # 10 s de pause + 4 s de trajet non écoulés (13 < 14)
    assert len(svc.client.gotos) == 1
    clk.t += 1; r.tick()
    assert svc.client.gotos[-1] == ("b", 0.5)
    clk.t += 23; r.tick()                     # 20 + 4 = 24 s : pas encore
    assert len(svc.client.gotos) == 2
    clk.t += 1; r.tick()
    assert [g[0] for g in svc.client.gotos] == ["a", "b", "a"]      # la boucle revient au début
    assert r.status(1)["mode"] == "running"


def test_rien_en_dehors_de_la_plage():
    svc, clk, r = runner(plan(), ts(2026, 12, 21, 6, 0))
    r.tick()
    assert svc.client.gotos == [] and r.status(1)["mode"] == "outside"


def test_commande_manuelle_suspend_puis_reprend():
    svc, clk, r = runner(plan(), ts(2026, 12, 21, 9, 0))
    r.tick()
    assert len(svc.client.gotos) == 1
    svc.last_manual[1] = clk.t + 5            # l'utilisateur prend la main
    clk.t += 20; r.tick()                     # la pause est écoulée, mais la patrouille est suspendue
    assert len(svc.client.gotos) == 1 and r.status(1)["mode"] == "suspended" and r.status(1)["resume_in"] > 0
    clk.t += 30; r.tick()                     # 50 s après la commande : toujours suspendue (délai = 60 s)
    assert len(svc.client.gotos) == 1
    clk.t += 20; r.tick()                     # > 60 s : elle reprend immédiatement
    assert len(svc.client.gotos) == 2 and r.status(1)["mode"] == "running"


def test_une_nouvelle_commande_manuelle_prolonge_la_suspension():
    svc, clk, r = runner(plan(), ts(2026, 12, 21, 9, 0))
    r.tick()
    svc.last_manual[1] = clk.t
    clk.t += 50; svc.last_manual[1] = clk.t; r.tick()      # nouvelle commande à +50 s
    clk.t += 50; r.tick()                                   # 50 s après la dernière : suspendue
    assert len(svc.client.gotos) == 1
    clk.t += 11; r.tick()
    assert len(svc.client.gotos) == 2


def test_fin_de_plage_retour_a_la_position_de_repos():
    svc, clk, r = runner(plan(), ts(2026, 12, 21, 17, 59, 50))
    r.tick()
    assert svc.client.gotos[-1][0] == "a"
    clk.t = ts(2026, 12, 21, 18, 0, 5); r.tick()
    assert svc.client.gotos[-1] == ("rest", None) and r.status(1)["mode"] == "outside"
    n = len(svc.client.gotos)
    clk.t += 30; r.tick()
    assert len(svc.client.gotos) == n                       # une seule fois
    # ... pas de repos désigné : on ne bouge pas
    svc2, clk2, r2 = runner(plan(rest_token=None), ts(2026, 12, 21, 17, 59, 50))
    r2.tick(); clk2.t = ts(2026, 12, 21, 18, 1); r2.tick()
    assert [g[0] for g in svc2.client.gotos] == ["a"]


def test_retour_au_repos_apres_inactivite_une_seule_fois():
    raw = plan(rest_after_s=120, patrols=[])
    svc, clk, r = runner(raw, ts(2026, 12, 21, 12, 0))
    svc.last_manual[1] = clk.t
    clk.t += 100; r.tick()
    assert svc.client.gotos == []
    clk.t += 25; r.tick()
    assert svc.client.gotos == [("rest", None)]
    clk.t += 500; r.tick()
    assert len(svc.client.gotos) == 1                       # pas de ping-pong tant qu'il n'y a pas de nouvelle commande
    svc.last_manual[1] = clk.t; clk.t += 130; r.tick()
    assert len(svc.client.gotos) == 2


def test_premiere_patrouille_ouverte_gagne_et_les_plages_se_chevauchant_ne_se_melangent_pas():
    raw = plan(patrols=[
        {"id": 2, "name": "B", "steps": [{"token": "b1", "dwell": 5}], "windows": [{"days": [1], "start": "08:00", "end": "18:00"}]},
        {"id": 1, "name": "A", "steps": [{"token": "a1", "dwell": 5}], "windows": [{"days": [1], "start": "08:00", "end": "12:00"}]}])
    svc, clk, r = runner(raw, ts(2026, 12, 21, 9, 0))
    r.tick(); assert svc.client.gotos[-1][0] == "a1"          # id 1 avant id 2
    clk.t = ts(2026, 12, 21, 13, 0); r.tick()
    assert svc.client.gotos[-1][0] == "b1"                    # A fermée : B prend le relais


def test_erreur_camera_reessai_espace_sans_boucle_serree():
    svc, clk, r = runner(plan(), ts(2026, 12, 21, 9, 0))
    svc.client.fail = True
    r.tick()
    assert r.status(1)["mode"] == "error" and "injoignable" in r.status(1)["error"]
    clk.t += 5; r.tick()
    assert svc.client.gotos == []                              # pas de nouvel essai avant 10 s
    svc.client.fail = False
    clk.t += 6; r.tick()
    assert svc.client.gotos == [("a", 0.5)] and r.status(1)["mode"] == "running" and r.status(1)["error"] is None


def test_camera_inconnue_du_service_ou_plan_retire():
    svc, clk, r = runner(plan(), ts(2026, 12, 21, 9, 0))
    r.set_plans({2: parse_plan(plan())})                      # caméra 2 : inconnue du service
    r.tick()
    assert svc.client.gotos == [] and 1 not in r.state
