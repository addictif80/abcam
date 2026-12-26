from datetime import datetime
from zoneinfo import ZoneInfo

from nvr_core.schedule import effective_mode, mode_at, parse_schedule

PARIS = ZoneInfo("Europe/Paris")


def ts(y, mo, d, h, mi=0):
    return datetime(y, mo, d, h, mi, tzinfo=PARIS).timestamp()


# 2026-12-21 est un lundi
WEEK = {"tz": "Europe/Paris", "windows": [
    {"days": [1, 2, 3, 4, 5], "from": "08:00", "to": "18:00", "mode": "event"},
    {"days": [1, 2, 3, 4, 5], "from": "12:00", "to": "13:00", "mode": "continuous"},
    {"days": [5, 6], "from": "22:00", "to": "06:00", "mode": "continuous"},       # traverse minuit
    {"days": [7], "from": "00:00", "to": "24:00", "mode": "event"},
]}


def test_fenetres_et_priorite_du_continu():
    s = parse_schedule(WEEK)
    assert mode_at(s, ts(2026, 12, 21, 7, 59)) == "off"
    assert mode_at(s, ts(2026, 12, 21, 8, 0)) == "event"           # début inclus
    assert mode_at(s, ts(2026, 12, 21, 12, 30)) == "continuous"    # chevauchement : continu gagne
    assert mode_at(s, ts(2026, 12, 21, 18, 0)) == "off"            # fin exclue
    assert mode_at(s, ts(2026, 12, 26, 12, 0)) == "off"            # samedi midi


def test_fenetre_qui_traverse_minuit_et_jour_entier():
    s = parse_schedule(WEEK)
    assert mode_at(s, ts(2026, 12, 25, 23, 0)) == "continuous"     # vendredi soir
    assert mode_at(s, ts(2026, 12, 26, 3, 0)) == "continuous"      # samedi 03:00 : suite de la fenêtre du vendredi
    assert mode_at(s, ts(2026, 12, 26, 23, 0)) == "continuous"     # samedi soir (jour 6 listé)
    assert mode_at(s, ts(2026, 12, 27, 3, 0)) == "continuous"      # dimanche 03:00 : suite du samedi
    assert mode_at(s, ts(2026, 12, 27, 12, 0)) == "event"          # dimanche : journée entière 00:00 → 24:00
    assert mode_at(s, ts(2026, 12, 27, 23, 59)) == "event"
    assert mode_at(s, ts(2026, 12, 28, 0, 0)) == "off"             # lundi 00:00


def test_changement_d_heure_utilise_l_heure_locale():
    s = parse_schedule({"tz": "Europe/Paris", "windows": [{"days": [7], "from": "01:30", "to": "04:00", "mode": "continuous"}]})
    assert mode_at(s, ts(2026, 3, 29, 3, 30)) == "continuous"      # nuit du passage à l'heure d'été (02:00 → 03:00)
    assert mode_at(s, ts(2026, 3, 29, 4, 0)) == "off"


def test_planning_invalide_n_enregistre_jamais():
    for raw in (None, "x", {}, {"windows": "x"}, {"tz": "Pas/Un/Fuseau", "windows": WEEK["windows"]},
                {"windows": [{"days": [8], "from": "08:00", "to": "09:00", "mode": "continuous"}]},
                {"windows": [{"days": [1], "from": "25:00", "to": "26:00", "mode": "continuous"}]},
                {"windows": [{"days": [1], "from": "08:00", "to": "08:00", "mode": "continuous"}]},
                {"windows": [{"days": [1], "from": "08:00", "to": "09:00", "mode": "toujours"}]},
                {"windows": [{"days": [], "from": "08:00", "to": "09:00", "mode": "event"}]}):
        assert mode_at(parse_schedule(raw), ts(2026, 12, 21, 8, 30)) == "off", raw


def test_mode_effectif():
    now = ts(2026, 12, 21, 9)
    assert effective_mode({"mode": "continuous"}, now) == "continuous"
    assert effective_mode({"mode": "event"}, now) == "event"
    assert effective_mode({"mode": "off"}, now) == "off"
    assert effective_mode({"mode": "schedule", "schedule": WEEK}, now) == "event"
    assert effective_mode({"mode": "schedule"}, now) == "off"
    assert effective_mode({"mode": "bizarre"}, now) == "off" and effective_mode(None, now) == "off"
