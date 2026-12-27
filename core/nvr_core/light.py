"""Lumière et sirène des caméras Tapo (projecteur / lumière blanche, sirène), avec le compte caméra et le protocole local de Tapo.

ONVIF n'expose pas ces fonctions sur les Tapo (le diagnostic ne liste que « média » et « PTZ ») : on passe par `pytapo` (bibliothèque communautaire, MIT, version FIGÉE),
qui parle au service HTTPS local de la caméra (port 443). Ce protocole n'est pas documenté officiellement : un micrologiciel peut le changer.
→ Tout est défensif : sonde des capacités, aucune commande tant que la caméra n'a pas confirmé la fonction, délais stricts, jamais d'exception vers l'appelant.

Sécurité : lumière et sirène s'éteignent TOUJOURS d'elles-mêmes (durée maximale) ; le compte caméra reste dans la mémoire du service (jamais journalisé).
"""
import logging
import threading
import time

log = logging.getLogger("nvr.light")

LIGHT_MAX_S = 900
LIGHT_DEFAULT_S = 120
SIREN_MAX_S = 60
SIREN_DEFAULT_S = 15
PROBE_TTL = 600.0
# Après un échec, on NE réessaie PAS vite : les caméras Tapo suspendent l'accès local après quelques mauvais identifiants (« Temporary Suspension »,
# jusqu'à ~30 min), ce qui bloquerait aussi l'application Tapo. Identifiants refusés : 1 h ; suspension annoncée : sa durée ; réseau / délai : 5 min.
RETRY_AFTER = {"auth": 3600.0, "locked": 1800.0, "network": 300.0, "timeout": 300.0, "failed": 900.0}
CALL_TIMEOUT = 15.0
RETRY_GAP = 2.0


class LightError(Exception):
    """code court : unsupported | timeout | auth | network | busy | failed"""

    def __init__(self, code: str):
        super().__init__(code)
        self.code = code


def default_factory(ip: str, user: str, pwd: str):
    from pytapo import Tapo                      # import tardif : le service démarre même sans la bibliothèque (la fonction est alors « indisponible »)
    # retryStok=False : UNE seule tentative d'authentification par appel (la bibliothèque en ferait plusieurs, ce qui déclenche l'antiblocage de la caméra)
    return Tapo(ip, user, pwd, retryStok=False, redactConfidentialInformation=True, printWarnInformation=False)


def _bounded(fn, timeout: float | None = None):
    """Exécute un appel bloquant avec un délai strict (pytapo n'en garantit pas)."""
    out: dict = {}
    timeout = CALL_TIMEOUT if timeout is None else timeout

    def run():
        try:
            out["v"] = fn()
        except BaseException as e:  # noqa: BLE001 — toute erreur de la bibliothèque devient un code court
            out["e"] = e
    t = threading.Thread(target=run, daemon=True, name="tapo-call")
    t.start()
    t.join(timeout)
    if t.is_alive():
        raise LightError("timeout")
    if "e" in out:
        raise _classify(out["e"])
    return out.get("v")


def _classify(e: BaseException) -> LightError:
    if isinstance(e, LightError):
        return e
    m = str(e).lower()
    if "suspension" in m or "try again in" in m:
        return LightError("locked")
    if any(w in m for w in ("invalid authentication", "wrong password", "invalid auth", "login", "credentials", "-40401", "-40411")):
        return LightError("auth")
    if any(w in m for w in ("not support", "method not found", "unsupported", "-40106", "-40210", "-40105", "no such")):
        return LightError("unsupported")
    if isinstance(e, (ConnectionError, TimeoutError, OSError)) or any(w in m for w in ("connection", "timed out", "unreachable", "refused", "max retries")):
        return LightError("network")
    return LightError("failed")


class LightService:
    def __init__(self, factory=None, clock=time.monotonic):
        self.factory = factory or default_factory
        self.clock = clock
        self.cache: dict[int, tuple[float, dict]] = {}
        self.timers: dict[tuple[int, str], threading.Timer] = {}
        self.locks: dict[int, threading.Lock] = {}
        self.lock = threading.Lock()

    def _lock(self, cid: int) -> threading.Lock:
        with self.lock:
            return self.locks.setdefault(cid, threading.Lock())

    def _client(self, cam: dict):
        return _bounded(lambda: self.factory(str(cam["ip"]), str(cam["username"]), str(cam["password"])))

    # --- capacités ------------------------------------------------------------------------------------------------------------------------------------
    def info(self, cid: int, cam: dict, force: bool = False) -> dict:
        """{"available": bool, "light": "whitelamp"|"floodlight"|"nightlight"|None, "siren": bool, "on": bool|None, "error": code|None}"""
        hit = self.cache.get(cid)
        if hit and not force and self.clock() - hit[0] < PROBE_TTL:
            res = dict(hit[1])
            if res.get("light") == "whitelamp":
                res["on"] = self._read_on(cid, cam, res)          # l'état change : relu à chaque demande (peu coûteux)
            return res
        res = {"available": False, "light": None, "siren": False, "on": None, "error": None}
        if not (cam.get("light") or {}).get("enabled"):
            return {**res, "error": "disabled"}              # fonction non activée pour cette caméra : AUCUN échange avec elle
        with self._lock(cid):
            try:
                t = self._client(cam)
            except LightError as e:
                res["error"] = e.code
                self.cache[cid] = (self.clock() - PROBE_TTL + RETRY_AFTER.get(e.code, 900.0), res)
                return res
            link_err = None                                           # problème de liaison (identifiants, réseau, délai) : inutile d'insister sur les autres sondes

            def probe(fn):
                nonlocal link_err
                try:
                    return True, _bounded(fn)
                except LightError as e:
                    if e.code in ("auth", "network", "timeout", "locked"):
                        link_err = link_err or e.code
                    return False, None
            ok, v = probe(lambda: t.getForceWhitelampState())
            if ok and v is not None:
                res["light"], res["on"] = "whitelamp", bool(v)
            for kind, fn in (("floodlight", lambda: t.getFloodlightCapability()), ("nightlight", lambda: t.getNightlightStatus())):
                if res["light"] or link_err:
                    break
                ok, _ = probe(fn)
                if ok:
                    res["light"] = kind
            if not link_err:
                ok, cfg = probe(lambda: t.getAlarmConfig())
                try:
                    modes = cfg[0]["result"]["alarm_mode"] if ok and isinstance(cfg, list) and cfg and isinstance(cfg[0], dict) else []
                    res["siren"] = any(str(m).lower() in ("sound", "siren") for m in modes)
                except (KeyError, IndexError, TypeError):
                    res["siren"] = False
            if link_err and not (res["light"] or res["siren"]):
                res["error"] = link_err
        res["available"] = bool(res["light"] or res["siren"])
        self.cache[cid] = (self.clock() - (PROBE_TTL - RETRY_AFTER.get(res["error"], 900.0) if res["error"] else 0), res)
        return dict(res)

    def _read_on(self, cid: int, cam: dict, res: dict) -> bool | None:
        try:
            t = self._client(cam)
            v = _bounded(lambda: t.getForceWhitelampState())
            return None if v is None else bool(v)
        except LightError:
            return res.get("on")

    # --- commandes ------------------------------------------------------------------------------------------------------------------------------------
    def set_light(self, cid: int, cam: dict, on: bool, seconds: int | None) -> dict:
        info = self.info(cid, cam)
        kind = info.get("light")
        if not kind:
            raise LightError(info.get("error") or "unsupported")
        with self._lock(cid):
            t = self._client(cam)
            if kind == "whitelamp":
                _bounded(lambda: t.setForceWhitelampState(bool(on)))
            elif kind == "floodlight":
                _bounded(lambda: t.manualFloodlightOp(bool(on)))
            else:
                _bounded(lambda: t.manualNightlightOp(bool(on)))
        self._cancel(cid, "light")
        if on:
            s = max(5, min(LIGHT_MAX_S, int(seconds or LIGHT_DEFAULT_S)))          # extinction automatique : jamais de lumière oubliée
            self._arm(cid, cam, "light", s)
            return {"on": True, "off_in": s}
        return {"on": False, "off_in": 0}

    def siren(self, cid: int, cam: dict, on: bool, seconds: int | None) -> dict:
        info = self.info(cid, cam)
        if not info.get("siren"):
            raise LightError(info.get("error") or "unsupported")
        with self._lock(cid):
            t = self._client(cam)
            _bounded(lambda: t.startManualAlarm() if on else t.stopManualAlarm())
        self._cancel(cid, "siren")
        if on:
            s = max(3, min(SIREN_MAX_S, int(seconds or SIREN_DEFAULT_S)))
            self._arm(cid, cam, "siren", s)
            return {"on": True, "off_in": s}
        return {"on": False, "off_in": 0}

    # --- extinction automatique -----------------------------------------------------------------------------------------------------------------------
    def _arm(self, cid: int, cam: dict, what: str, seconds: int) -> None:
        def off():
            for attempt in range(3):                         # trois essais : une lumière / une sirène qui ne s'éteint pas est un vrai problème
                try:
                    (self.set_light if what == "light" else self.siren)(cid, cam, False, None)
                    return
                except LightError as e:
                    log.warning("extinction automatique %s caméra %s : %s (essai %d)", what, cid, e.code, attempt + 1)
                    time.sleep(RETRY_GAP)
        t = threading.Timer(seconds, off)
        t.daemon = True
        with self.lock:
            self.timers[(cid, what)] = t
        t.start()

    def _cancel(self, cid: int, what: str) -> None:
        with self.lock:
            t = self.timers.pop((cid, what), None)
        if t:
            t.cancel()

    def shutdown(self) -> None:
        with self.lock:
            ts = list(self.timers.values())
            self.timers.clear()
        for t in ts:
            t.cancel()
