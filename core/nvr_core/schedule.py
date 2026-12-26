"""Planning hebdomadaire d'enregistrement : fenêtres horaires (heure locale du serveur) par jours de la semaine, chacune « continu » ou « sur événement ».
Format : {"tz": "Europe/Paris", "windows": [{"days": [1,2,3,4,5], "from": "08:00", "to": "18:30", "mode": "continuous"}]}   (jours : 1 = lundi … 7 = dimanche).
Une fenêtre dont la fin précède le début traverse minuit (22:00 → 06:00). « 24:00 » est une fin valide. Hors fenêtre : pas d'enregistrement.
En cas de chevauchement, « continu » l'emporte sur « sur événement »."""
from dataclasses import dataclass, field
from datetime import datetime, timezone
from zoneinfo import ZoneInfo

MAX_WINDOWS = 28


@dataclass
class Window:
    days: frozenset
    start: int            # minutes depuis minuit
    end: int
    mode: str             # continuous | event


@dataclass
class Schedule:
    tz: str = "Europe/Paris"
    windows: list = field(default_factory=list)


def _minutes(v) -> int:
    h, m = str(v).split(":")
    h, m = int(h), int(m)
    if not (0 <= m < 60 and (0 <= h < 24 or (h == 24 and m == 0))):
        raise ValueError("heure invalide")
    return h * 60 + m


def parse_schedule(raw) -> Schedule:
    """Planning invalide ou absent → aucune fenêtre (donc aucun enregistrement : jamais d'enregistrement involontaire)."""
    if not isinstance(raw, dict):
        return Schedule()
    try:
        tz = str(raw.get("tz") or "Europe/Paris")
        ZoneInfo(tz)
    except Exception:  # noqa: BLE001
        return Schedule()
    out = []
    for w in (raw.get("windows") or [])[:MAX_WINDOWS]:
        try:
            days = frozenset(int(d) for d in w["days"])
            if not days or not days <= set(range(1, 8)) or w.get("mode") not in ("continuous", "event"):
                continue
            s, e = _minutes(w["from"]), _minutes(w["to"])
            if s == e:
                continue
            out.append(Window(days, s, e, w["mode"]))
        except (KeyError, ValueError, TypeError, AttributeError):
            continue
    return Schedule(tz, out)


def mode_at(sch: Schedule, now: float) -> str:
    """'continuous' | 'event' | 'off' à l'instant `now` (secondes UTC)."""
    local = datetime.fromtimestamp(now, timezone.utc).astimezone(ZoneInfo(sch.tz))
    minute, day = local.hour * 60 + local.minute, local.isoweekday()
    prev = 7 if day == 1 else day - 1
    best = "off"
    for w in sch.windows:
        if w.start < w.end:
            hit = day in w.days and w.start <= minute < w.end
        else:                                              # traverse minuit
            hit = (day in w.days and minute >= w.start) or (prev in w.days and minute < w.end)
        if hit:
            if w.mode == "continuous":
                return "continuous"
            best = "event"
    return best


def effective_mode(rec: dict | None, now: float) -> str:
    """Mode réellement actif d'une caméra : le mode fixe, ou celui que donne le planning à cet instant."""
    mode = (rec or {}).get("mode")
    if mode == "schedule":
        return mode_at(parse_schedule((rec or {}).get("schedule")), now)
    return mode if mode in ("continuous", "event") else "off"
