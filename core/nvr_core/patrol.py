"""Patrouilles PTZ : suite de positions avec durée, plages horaires (heure locale), plusieurs patrouilles par caméra.
Règles : une seule patrouille active par caméra (la première, par identifiant, dont une plage est ouverte) ; une commande manuelle
SUSPEND la patrouille, qui reprend après `resume_s` ; à la fin d'une plage (ou sans patrouille), retour à la position de repos."""
import logging
import threading
import time
from dataclasses import dataclass, field
from datetime import datetime, time as dtime
from zoneinfo import ZoneInfo

from .onvif import OnvifError

log = logging.getLogger("nvr.patrol")
TRAVEL_S = 4          # temps laissé à la caméra pour rejoindre une position avant de compter la pause
ERROR_BACKOFF_S = 10


@dataclass
class Step:
    token: str
    dwell: int


@dataclass
class Window:
    days: frozenset      # jours ISO : 1 = lundi … 7 = dimanche
    start: dtime
    end: dtime


@dataclass
class Patrol:
    id: int
    name: str
    speed: float | None
    steps: list
    windows: list


@dataclass
class Plan:
    patrols: list = field(default_factory=list)
    rest_token: str | None = None
    resume_s: int = 60
    rest_after_s: int = 0
    tz: str = "Europe/Paris"


def _t(v: str) -> dtime:
    h, m = v.split(":")
    return dtime(int(h), int(m))


def parse_plan(raw: dict | None) -> Plan:
    """Construit un plan depuis la charge de synchronisation ; tout élément invalide est ignoré (jamais d'exception)."""
    plan = Plan()
    if not isinstance(raw, dict):
        return plan
    try:
        plan.tz = str(raw.get("tz") or "Europe/Paris")
        ZoneInfo(plan.tz)
    except Exception:  # noqa: BLE001
        plan.tz = "Europe/Paris"
    plan.rest_token = raw.get("rest_token") if isinstance(raw.get("rest_token"), str) else None
    plan.resume_s = max(5, min(3600, int(raw.get("resume_s") or 60)))
    plan.rest_after_s = max(0, min(86400, int(raw.get("rest_after_s") or 0)))
    for p in raw.get("patrols") or []:
        try:
            steps = [Step(str(s["token"]), max(1, min(3600, int(s["dwell"])))) for s in p.get("steps", [])]
            wins = []
            for w in p.get("windows", []):
                days = frozenset(int(d) for d in w["days"] if 1 <= int(d) <= 7)
                st, en = _t(w["start"]), _t(w["end"])
                if days and st != en:
                    wins.append(Window(days, st, en))
            sp = p.get("speed")
            if steps and wins:
                plan.patrols.append(Patrol(int(p["id"]), str(p.get("name", "")), None if sp in (None, "") else max(0.05, min(1.0, float(sp))), steps, wins))
        except (KeyError, ValueError, TypeError):
            continue
    plan.patrols.sort(key=lambda p: p.id)
    return plan


def window_active(w: Window, now: datetime) -> bool:
    d, t = now.isoweekday(), now.time()
    if w.start < w.end:
        return d in w.days and w.start <= t < w.end
    prev = 7 if d == 1 else d - 1                       # plage de nuit (ex. 22:00 → 06:00) : le matin appartient au jour précédent
    return (d in w.days and t >= w.start) or (prev in w.days and t < w.end)


@dataclass
class State:
    patrol_id: int | None = None
    idx: int = 0
    next_at: float = 0.0
    patrolling: bool = False
    mode: str = "idle"          # idle | running | suspended | outside | error
    resume_at: float = 0.0
    error: str | None = None
    rested_for: float = -1.0    # dernière commande manuelle pour laquelle le retour au repos a déjà été fait


class PatrolRunner:
    def __init__(self, service, clock=time.time):
        self.service, self.clock = service, clock
        self.plans: dict[int, Plan] = {}
        self.state: dict[int, State] = {}
        self.lock = threading.Lock()

    def set_plans(self, plans: dict[int, Plan]) -> None:
        with self.lock:
            self.plans = plans
            for cid in [c for c in self.state if c not in plans]:
                del self.state[cid]

    def status(self, cid: int) -> dict:
        st, now = self.state.get(cid), self.clock()
        if not st:
            return {"mode": "idle"}
        plan = self.plans.get(cid)
        pat = next((p for p in plan.patrols if p.id == st.patrol_id), None) if plan else None
        return {"mode": st.mode, "patrol": pat.name if pat else None, "step": st.idx, "resume_in": max(0, int(st.resume_at - now)) if st.mode == "suspended" else 0, "error": st.error}

    def _goto(self, cid: int, token: str, speed: float | None) -> None:
        cl = self.service._client(cid)
        with cl.lock:
            cl.goto_preset(token, speed)
        if hasattr(self.service, "last_ptz"):
            self.service.last_ptz[cid] = self.clock()          # la patrouille aussi déplace la caméra : pause de la détection de mouvement

    def tick(self) -> None:
        with self.lock:
            plans = dict(self.plans)
        now = self.clock()
        for cid, plan in plans.items():
            st = self.state.setdefault(cid, State())
            if self.service._client(cid) is None:
                st.mode = "idle"
                continue
            try:
                self._tick_one(cid, plan, st, now)
            except OnvifError as e:
                st.mode, st.error, st.next_at = "error", str(e)[:120], now + ERROR_BACKOFF_S
                log.warning("patrouille caméra %s : %s", cid, e)

    def _tick_one(self, cid: int, plan: Plan, st: State, now: float) -> None:
        local = datetime.fromtimestamp(now, ZoneInfo(plan.tz))
        active = next((p for p in plan.patrols if any(window_active(w, local) for w in p.windows)), None)
        manual = self.service.last_manual.get(cid, 0.0)
        if now < manual + plan.resume_s and (active is not None or st.patrolling):
            st.mode, st.resume_at = "suspended", manual + plan.resume_s          # la main a été prise : la patrouille attend
            return
        if active is None:
            if st.patrolling:                                                    # fin de plage : retour au repos
                st.patrolling, st.patrol_id, st.mode = False, None, "outside"
                if plan.rest_token:
                    self._goto(cid, plan.rest_token, None)
            elif plan.rest_after_s and plan.rest_token and manual and now >= manual + plan.rest_after_s and st.rested_for != manual:
                st.rested_for = manual                                           # inactivité : retour au repos, une seule fois
                self._goto(cid, plan.rest_token, None)
            st.mode, st.error = "outside" if plan.patrols else "idle", None
            return
        if active.id != st.patrol_id:
            st.patrol_id, st.idx, st.next_at, st.patrolling = active.id, 0, now, True
        st.patrolling = True
        if now >= st.next_at:
            step = active.steps[st.idx % len(active.steps)]
            self._goto(cid, step.token, active.speed)
            st.idx = (st.idx + 1) % len(active.steps)
            st.next_at = now + step.dwell + TRAVEL_S
            st.error = None
        st.mode = "running"

    def run_forever(self, stop: threading.Event, period: float = 1.0) -> None:
        while not stop.wait(period):
            try:
                self.tick()
            except Exception:  # noqa: BLE001 — la boucle ne doit jamais s'arrêter
                log.exception("erreur inattendue dans la boucle de patrouille")
