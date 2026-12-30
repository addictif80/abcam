"""API locale de nvr-core (HTTP/JSON sur socket Unix, accès réservé au groupe du socket).
Aucune de ces routes n'est joignable depuis le réseau ; Laravel y accède après avoir contrôlé les droits de l'utilisateur."""
import base64
import ipaddress
import json
import os
import re
import shutil
import subprocess
import logging
import threading
import time
import uuid
from datetime import datetime, timezone
from http.server import BaseHTTPRequestHandler
from pathlib import Path

from . import __version__, discovery, onvif, rtsp
from .g2api import G2Error, Go2rtc, Syncer
from .onvif import OnvifClient, OnvifError
from .patrol import PatrolRunner, parse_plan
from .recorder import RecorderManager, parse_cfg
from .detector import MotionManager
from . import ai as aimod
from . import integrity as integritymod
from . import faces as facesmod
from . import retention
from . import offsite as offsitemod
from .light import LightError, LightService
from . import ldapdir, media
from .events import EventManager
from .eventrec import EventRecorder
from .motion import parse_detect
from .ring import Ring
from .db import Db
from .go2rtc import InvalidCamera, build_rtsp_url
from .storage import volume_ready

MAX_BODY = 262144

log = logging.getLogger("nvr.api")


class Config:
    def __init__(self):
        self.storage_root = os.environ.get("NVR_STORAGE_ROOT", "/mnt/nvr")
        self.require_mount = os.environ.get("NVR_REQUIRE_MOUNT", "1") != "0"
        self.runtime_json = os.environ.get("NVR_RUNTIME_JSON", "/etc/nvr/runtime.json")
        self.go2rtc_sock = os.environ.get("NVR_GO2RTC_SOCKET", "/run/nvr/go2rtc.sock")
        self.db_dsn = os.environ.get("NVR_DB", "")
        self.rtsp_port = int(os.environ.get("NVR_RTSP_PORT", "8554"))
        self.segment_s = max(2, min(600, int(os.environ.get("NVR_SEGMENT_SECONDS", "60"))))
        self.ring_dir = os.environ.get("NVR_RING_DIR", "/run/nvr-core/ring")
        # Fournisseur d'IA : l'adresse est FIXE en production ; ces deux variables n'existent que pour les essais (serveur simulé local).
        self.integrity_key = os.environ.get("NVR_INTEGRITY_KEY", "/etc/nvr/secrets/integrity.key")      # clé du journal d'intégrité (hors base) ; absente → intégrité désactivée, jamais bloquant
        self.dump_dir = os.environ.get("NVR_DUMP_DIR", "/var/lib/nvr/dumps")                  # exports de la base et de la configuration (déposés chaque nuit par nvr-dump)
        self.ai_base_url = os.environ.get("NVR_AI_BASE_URL", aimod.BASE_URL)
        self.ai_verify_tls = os.environ.get("NVR_AI_VERIFY_TLS", "1") != "0"

    def allowed_subnets(self) -> list[str]:
        try:
            return list(json.loads(Path(self.runtime_json).read_text()).get("scan_subnets", []))
        except (OSError, ValueError):
            return []


class ScanJobs:
    """Une seule recherche à la fois ; les résultats restent 15 minutes."""

    def __init__(self, scanner):
        self.scanner = scanner
        self.jobs: dict[str, dict] = {}
        self.lock = threading.Lock()

    def start(self, nets) -> str:
        with self.lock:
            if any(j["state"] == "running" for j in self.jobs.values()):
                raise discovery.ScanRefused("une recherche est déjà en cours")
            now = time.time()
            for k in [k for k, j in self.jobs.items() if now - j["at"] > 900]:
                del self.jobs[k]
            jid = uuid.uuid4().hex
            self.jobs[jid] = {"state": "running", "progress": 0, "results": [], "at": now, "error": None}
        threading.Thread(target=self._run, args=(jid, nets), daemon=True).start()
        return jid

    def _run(self, jid, nets):
        job = self.jobs[jid]
        try:
            job["results"] = self.scanner(nets, lambda done, total: job.__setitem__("progress", int(100 * done / max(total, 1))))
            job["state"] = "done"
        except Exception as e:  # noqa: BLE001 — le résultat d'une tâche ne doit jamais faire tomber le service
            job["state"], job["error"] = "failed", f"{type(e).__name__}"
        job["progress"] = 100

    def get(self, jid: str) -> dict | None:
        j = self.jobs.get(jid)
        return {k: j[k] for k in ("state", "progress", "results", "error")} if j else None


def default_scanner(nets, progress):
    ip_out = subprocess.run(["ip", "-4", "-o", "addr"], capture_output=True, text=True).stdout
    wsd = discovery.ws_discovery(discovery.local_ips_in(nets, ip_out))
    wsd = [w for w in wsd if any(ipaddress.ip_address(w["ip"]) in n for n in nets)]
    ports = discovery.port_scan(nets, progress=progress)
    return discovery.merge(wsd, ports, discovery.read_arp())


class Service:
    def __init__(self, cfg: Config, scanner=default_scanner, g2: Go2rtc | None = None, db: Db | None = None):
        self.cfg = cfg
        self.db = db or (Db(cfg.db_dsn) if cfg.db_dsn else None)
        self.rec = RecorderManager(self.db, cfg.storage_root, cfg.rtsp_port, cfg.segment_s, require_mount=cfg.require_mount) if self.db else None
        self.jobs = ScanJobs(scanner)
        self.g2 = g2 or Go2rtc(cfg.go2rtc_sock)
        self.syncer = Syncer(self.g2)
        self.cams: dict[int, dict] = {}              # caméras connues par la dernière synchro (identifiants en mémoire seulement)
        self.light = LightService()
        ikey = integritymod.load_key(cfg.integrity_key) if self.db else None
        self.integrity = integritymod.Integrity(self.db, cfg.storage_root, ikey) if (ikey and self.db) else None
        integritymod.install(self.integrity)
        self.purge_job: dict = {"state": "idle"}
        self.cam_regions: dict[int, tuple[list, list]] = {}           # caméra -> (zones, masques) de détection : aussi appliqués avant toute analyse de visages
        engine = None
        models = os.environ.get("NVR_FACE_MODELS", "/opt/nvr/models")
        if (Path(models) / "face_recognition_sface_2021dec.onnx").is_file():             # rien à essayer sans les modèles
            try:
                if facesmod.cv_ok():
                    engine = facesmod.CvEngine(models)
                else:
                    log.warning("OpenCV indisponible : reconnaissance de visages éteinte")
            except Exception as e:  # noqa: BLE001 — OpenCV ou modèles absents : la fonction reste simplement éteinte
                log.warning("reconnaissance de visages indisponible (%s)", type(e).__name__)
        self.faces = facesmod.Faces(self.db, cfg.storage_root, engine, grab=self._grab_frame, regions=lambda cid: self.cam_regions.get(cid, ([], [])), tz=os.environ.get("NVR_TZ", "Europe/Paris")) if self.db else None
        self.offsite = offsitemod.Replicator(self.db, {"vol": cfg.storage_root, "dump": cfg.dump_dir}) if self.db else None
        if self.offsite:
            self.offsite.integrity = self.integrity
        offsitemod.install(self.offsite)
        self.light = LightService()
        self.onvif: dict[int, tuple] = {}            # id -> (signature, client)
        self.last_manual: dict[int, float] = {}      # dernière commande manuelle par caméra (suspend les patrouilles)
        self.patrols = PatrolRunner(self)
        self.last_ptz: dict[int, float] = {}          # dernier mouvement PTZ (manuel OU patrouille) : pause de la détection de mouvement
        self.ring = Ring(cfg.ring_dir, cfg.rtsp_port) if self.db else None
        self.events = EventManager(self.db, cfg.storage_root, cfg.require_mount, self._grab_frame, self.ring, cfg.segment_s) if self.db else None
        self.motion = MotionManager(self.events, cfg.rtsp_port, self.last_ptz) if self.events else None
        self.ai = aimod.AiManager(self.db, self._grab_frame, ffmpeg=shutil.which("ffmpeg") or "ffmpeg", models_dir=os.environ.get("NVR_FACE_MODELS", "/opt/nvr/models")) if self.db else None
        if self.ai:
            self.events.ai = self.ai
        if self.faces and self.events:
            self.events.faces = self.faces
        self.exporter = media.Exporter(self.db, cfg.storage_root, cfg.require_mount) if self.db else None
        self.eventrec = None
        self._modes: dict[int, str] = {}
        if self.rec:
            self.rec.extra_maintenance.append(self.exporter.purge)
            self.rec.extra_maintenance.append(self.ai.purge_log)
            self.eventrec = EventRecorder(self.db, cfg.storage_root, cfg.require_mount, self.ring, self.rec.effective_mode, can_write=lambda: not self.rec.disk_full)
            self.events.recorder, self.events.mode_of = self.eventrec, self.rec.effective_mode
            self.rec.on_tick += [self.eventrec.step, self._schedule_tick]

    def ip_allowed(self, ip: str) -> bool:
        try:
            a = ipaddress.ip_address(ip)
        except ValueError:
            return False
        return any(a in ipaddress.ip_network(n, strict=False) for n in self.cfg.allowed_subnets())

    # --- routes -------------------------------------------------------------------------------------
    def health(self):
        return 200, {"ok": True, "version": __version__, "storage_ready": volume_ready(self.cfg.storage_root, self.cfg.require_mount)}

    def scan_start(self, body):
        nets = discovery.validate_subnets(list(body.get("subnets") or self.cfg.allowed_subnets()), self.cfg.allowed_subnets())
        return 202, {"job_id": self.jobs.start(nets)}

    def scan_get(self, jid):
        j = self.jobs.get(jid)
        return (200, j) if j else (404, {"error": "inconnu"})

    def probe(self, body):
        ip = str(body.get("ip", ""))
        if not self.ip_allowed(ip):
            return 403, {"error": "adresse hors des sous-réseaux autorisés"}
        user, pwd = str(body.get("username", "")), str(body.get("password", ""))
        port = int(body.get("rtsp_port", 554))
        build_rtsp_url(ip, port, "x", user or "u", pwd)  # valide IP privée / port / identifiants
        res = {}
        for key, default in (("main", "stream1"), ("sub", "stream2")):
            res[key] = rtsp.describe(ip, port, str(body.get(f"{key}_path", default)), user, pwd)
        dev = onvif.get_device_information(ip, int(body.get("onvif_port", 2020)), user, pwd) if user else None
        ok = res["main"]["ok"] or res["sub"]["ok"]
        auth_failed = any(r["status"] == 401 for r in res.values())
        return 200, {"ok": ok, "auth_failed": auth_failed, "main": res["main"], "sub": res["sub"], "device": dev}

    def snapshot(self, body):
        ip = str(body.get("ip", ""))
        if not self.ip_allowed(ip):
            return 403, {"error": "adresse hors des sous-réseaux autorisés"}
        url = build_rtsp_url(ip, int(body.get("rtsp_port", 554)), str(body.get("path", "stream2")), str(body.get("username", "")), str(body.get("password", "")))
        name = "probe_" + uuid.uuid4().hex[:16]
        try:
            self.g2.put(name, url)
            jpg = self.g2.frame_jpeg(name)
        finally:
            try:
                self.g2.delete(name)
            except G2Error:
                pass
        return (200, {"jpeg_b64": base64.b64encode(jpg).decode()}) if jpg else (502, {"error": "aucune image reçue"})

    def sync(self, body):
        cams = body.get("cameras")
        if not isinstance(cams, list) or len(cams) > 200:
            return 400, {"error": "liste invalide"}
        cams = [c for c in cams if isinstance(c, dict) and self.ip_allowed(str(c.get("ip", "")))]
        self.cams = {int(c["id"]): c for c in cams if isinstance(c.get("id"), int) and c.get("enabled", True)}
        if self.offsite:
            try:
                self.offsite.configure(body.get("offsite") if isinstance(body.get("offsite"), dict) else None)       # adresse, compte, mot de passe, clé : en mémoire seulement
            except Exception:  # noqa: BLE001 — la copie hors site ne gêne jamais la synchronisation des caméras
                log.exception("copie hors site : configuration")
        if self.faces:
            fb = body.get("faces") if isinstance(body.get("faces"), dict) else {}
            self.faces.configure(bool(fb.get("enabled")), {cid for cid, c in self.cams.items() if isinstance(c.get("faces"), dict) and c["faces"].get("enabled")}, int(fb.get("unnamed_days") or 7))
        self.ai_raw = body.get("ai") if isinstance(body.get("ai"), dict) else None             # configuration IA (clé en mémoire seulement, comme les identifiants caméras)
        if self.motion:
            self._apply_detection()
        if self.rec:
            self.rec.apply({cid: parse_cfg(c.get("record")) for cid, c in self.cams.items()})
        self.patrols.set_plans({cid: parse_plan(c.get("ptz_plan")) for cid, c in self.cams.items() if c.get("ptz_plan")})
        return 200, self.syncer.sync(cams)

    # --- PTZ ------------------------------------------------------------------------------------------------------
    def _client(self, cid: int) -> OnvifClient | None:
        c = self.cams.get(cid)
        if not c:
            return None
        sig = (c["ip"], int(c.get("onvif_port", 2020)), c["username"], c["password"])
        cur = self.onvif.get(cid)
        if not cur or cur[0] != sig:
            cur = (sig, OnvifClient(sig[0], sig[1], sig[2], sig[3]))
            self.onvif[cid] = cur
        return cur[1]

    def light_api(self, cid: int, what: str, method: str, body: dict):
        """Lumière / sirène : { "on": bool, "seconds": int } ; réponses courtes, jamais le texte d'une erreur de la bibliothèque."""
        cam = self.cams.get(cid)
        if not cam:
            return 404, {"error": "inconnue"}
        try:
            if what == "info" and method == "GET":
                return 200, self.light.info(cid, cam, force=bool(body.get("force")))
            if method != "POST" or not isinstance(body.get("on"), bool):
                return 400, {"error": "requête invalide"}
            sec = body.get("seconds")
            sec = sec if isinstance(sec, int) and not isinstance(sec, bool) else None
            r = self.light.set_light(cid, cam, body["on"], sec) if what == "light" else self.light.siren(cid, cam, body["on"], sec)
            if body["on"]:
                self.last_ptz[cid] = time.time()          # la lumière change l'image : la détection de mouvement fait une pause, comme pour un mouvement PTZ
            return 200, {"ok": True, **r}
        except LightError as e:
            return (200 if what == "info" else 502), {"ok": False, "code": e.code}

    def ptz(self, cid: int, action: str, method: str, body: dict):
        cl = self._client(cid)
        if cl is None:
            return 404, {"error": "caméra inconnue du service (synchronisation en attente ?)"}
        with cl.lock:
            if action == "caps" and method == "GET":
                return 200, cl.capabilities()      # OnvifError -> 502 : l'appelant sait que la lecture a échoué (≠ « aucune capacité »)
            if action == "position" and method == "GET":
                return 200, cl.position()          # lecture seule ; 502 si la caméra ne la donne pas
            if action == "presets" and method == "GET":
                return 200, {"presets": cl.presets()}
            if action == "status" and method == "GET":
                return 200, self.patrols.status(cid)
            if method != "POST":
                return 404, {"error": "not found"}
            caps = cl.capabilities()
            if action == "move":
                if not (caps["pan_tilt"] or caps["zoom"]):
                    return 409, {"error": "cette caméra ne se pilote pas"}
                pan, tilt, zoom = (float(body.get(k, 0) or 0) for k in ("pan", "tilt", "zoom"))
                cl.continuous_move(pan if caps["pan_tilt"] else 0, tilt if caps["pan_tilt"] else 0, zoom if caps["zoom"] else 0, float(body.get("seconds", 1.0)))
            elif action == "stop":
                cl.stop()
            elif action == "preset" and caps["presets"]:
                self.last_manual[cid] = time.time()
                return 200, {"token": cl.set_preset(str(body.get("name", "")))}
            elif action == "goto" and caps["presets"]:
                cl.goto_preset(str(body.get("token", "")), body.get("speed"))
            elif action == "preset/delete" and caps["presets"]:
                cl.remove_preset(str(body.get("token", "")))
            elif action == "event" and caps["presets"]:
                # Un événement appelle une position : la patrouille est suspendue `hold_s` secondes, puis reprend.
                hold = max(5, min(3600, int(body.get("hold_s", 60))))
                cl.goto_preset(str(body.get("token", "")))
                self.last_ptz[cid] = time.time()
                self.last_manual[cid] = time.time() + hold - self._plan_resume(cid)
                return 200, {"ok": True}
            elif action == "home" and caps["home"]:
                cl.goto_home()
            elif action == "sethome" and caps["home"]:
                cl.set_home()
            else:
                return 409, {"error": "fonction non prise en charge par cette caméra"}
            self.last_manual[cid] = time.time()
            self.last_ptz[cid] = time.time()
            return 200, {"ok": True}

    def _plan_resume(self, cid: int) -> int:
        plan = self.patrols.plans.get(cid)
        return plan.resume_s if plan else 60

    def _grab_frame(self, cid: int) -> bytes | None:
        """Image pleine résolution (flux principal) au moment d'un événement ; à défaut, le flux secondaire."""
        for kind in ("main", "sub"):
            try:
                jpg = self.g2.frame_jpeg(f"cam{cid}_{kind}", timeout=12)
                if jpg:
                    return jpg
            except G2Error:
                pass
        return None

    def _apply_detection(self) -> None:
        cfgs = {}
        for cid, c in self.cams.items():
            rec = c.get("record") or {}
            cfg = parse_detect(rec.get("detect"))
            cfgs[cid] = cfg
            parsed = parse_cfg(rec)
            self.events.configure(cid, cfg, parsed.pre_s, parsed.post_s)
        # Tampon glissant : seulement pour les caméras surveillées qui n'enregistrent PAS en continu (sinon les segments suffisent)
        ring = {cid: bool(parse_cfg(self.cams[cid].get("record") or {}).audio) for cid, g in cfgs.items() if g.enabled and self.rec.effective_mode(cid) != "continuous"}
        self.ring.apply(ring)                                          # caméra -> le son est-il gardé dans le tampon ?
        self.motion.apply(cfgs)
        self.cam_regions = {cid: (list(g.zones), list(g.masks)) for cid, g in cfgs.items()}
        if self.ai:
            g = aimod.parse_global(getattr(self, "ai_raw", None), self.cfg.ai_base_url, self.cfg.ai_verify_tls)
            self.ai.configure(g, {cid: aimod.parse_cam((self.cams[cid].get("ai") if g.enabled else None), cfgs[cid].zones, cfgs[cid].masks) for cid in cfgs})

    def _schedule_tick(self) -> None:
        """Un planning change le mode actif d'une caméra à heure fixe : le tampon glissant suit (démarré hors enregistrement continu)."""
        modes = {cid: self.rec.effective_mode(cid) for cid in self.cams}
        if modes != self._modes:
            self._modes = modes
            if self.motion:
                self._apply_detection()

    def ldap(self, path: str, body: dict):
        """Annuaire LDAP (lecture seule) pour le panel : le mot de passe d'une personne ne fait que transiter ici, jamais journalisé ni conservé."""
        try:
            cfg = ldapdir.Cfg.parse(body.get("config"))
        except ValueError:
            return 400, {"error": "configuration LDAP invalide"}
        try:
            if path == "/ldap/authenticate":
                return 200, {"identity": ldapdir.authenticate(cfg, str(body.get("login", "")), str(body.get("password", "")))}
            if path == "/ldap/find-by-mail":
                r = ldapdir.find_by_mail(cfg, str(body.get("mail", "")))
                if r is None:
                    return 404, {"error": "introuvable"}
                return (409, {"error": "ambigu"}) if r.get("ambiguous") else (200, {"identity": r})
            if path == "/ldap/lookup":
                ident = ldapdir.lookup(cfg, str(body.get("login", "")))
                return (200, {"identity": ident}) if ident else (404, {"error": "introuvable"})
            return 200, {"steps": ldapdir.self_test(cfg)}
        except ldapdir.Refused:
            return 401, {"error": "refused"}
        except ldapdir.Unavailable as e:
            return 503, {"error": str(e)}

    def faces_api(self, method: str, action: str, body: dict):
        """Reconnaissance de visages : actions des administrateurs (fusion, scission, suppression). Les noms, eux, sont écrits par le panneau (simple renommage en base)."""
        if not self.faces:
            return 503, {"error": "indisponible"}
        try:
            if method == "GET" and action == "status":
                return 200, self.faces.status()
            if method == "POST" and action == "merge":
                return 200, {"ok": self.faces.merge(int(body.get("from")), int(body.get("into")))}
            if method == "POST" and action == "split":
                new = self.faces.split(int(body.get("sample_id")))
                return 200, {"ok": new is not None, "person_id": new}
            if method == "POST" and action == "delete":
                return 200, {"ok": self.faces.delete_person(int(body.get("person_id")))}
            if method == "POST" and action == "delete-all":
                return 200, {"ok": True, "deleted": self.faces.delete_all()}
        except (TypeError, ValueError):
            return 400, {"error": "paramètres invalides"}
        return 404, {"error": "not found"}

    def purge_all_start(self, body: dict):
        """Purge totale des enregistrements locaux, en tâche de fond (une seule à la fois). Demandée par le panneau après confirmation d'un super-administrateur."""
        if not self.db or not self.rec:
            return 503, {"error": "enregistrement non configuré"}
        if self.purge_job.get("state") == "running":
            return 409, {"error": "une purge est déjà en cours"}
        include_locked = body.get("include_locked") is True
        self.purge_job = {"state": "running", "include_locked": include_locked, "started_at": time.time(), "segments": 0, "events": 0, "failed": 0, "bytes": 0}

        def work():
            try:
                r = retention.purge_all(self.db, self.cfg.storage_root, datetime.now(timezone.utc), include_locked, self.cfg.require_mount, grace_s=int(os.environ.get("NVR_PURGE_GRACE_S", "150")), progress=lambda p: self.purge_job.update(p))
                self.purge_job.update(r)
                self.purge_job.update({"state": "skipped" if r.get("skipped") else "done", "finished_at": time.time()})
                log.warning("purge totale terminée : %s", {k: v for k, v in r.items()})
            except Exception:  # noqa: BLE001
                log.exception("purge totale")
                self.purge_job.update({"state": "error", "finished_at": time.time()})
        threading.Thread(target=work, daemon=True, name="purge-all").start()
        return 202, {"ok": True}

    def offsite_api(self, method: str, action: str, body: dict):
        """Copie hors site : navigation (identifiants fournis, rien n'est enregistré), état et actions. Erreurs = codes courts, jamais de détail de la bibliothèque."""
        from .offsite_smb import SmbError
        if not self.offsite:
            return 503, {"error": "indisponible"}
        try:
            if method == "POST" and action in ("shares", "folders", "mkdir", "test"):
                return 200, {"ok": True, "data": offsitemod.Replicator.browse(body, action)}
            if method == "POST" and action == "newkey":
                from . import offsite_crypto as _oc
                return 200, {"key": _oc.encode_key(_oc.new_key())}
            if method == "GET" and action == "status":
                return 200, self.offsite.status()
            if method == "POST" and action == "retry":
                return 200, {"ok": True, "pending": self.offsite.retry_failed()}
            if method == "POST" and action in ("verify", "restore-test"):
                if not (self.offsite.cfg and self.offsite.cfg.ok):
                    return 409, {"ok": False, "code": "config"}
                threading.Thread(target=self.offsite.verify if action == "verify" else self.offsite.restore_test, daemon=True, name="offsite-" + action).start()
                return 202, {"ok": True}
        except SmbError as e:
            return 200, {"ok": False, "code": e.code, "detail": re.sub(r"[^A-Za-z0-9_ ().:x-]", "", e.detail or "")[:80]}      # détail technique pour le diagnostic : jamais d'adresse ni d'identifiant
        except Exception:  # noqa: BLE001
            log.exception("copie hors site : %s", action)
            return 200, {"ok": False, "code": "protocol"}
        return 404, {"error": "not found"}

    def ai_test(self, body: dict):
        """Test de connexion du fournisseur d'IA avec les valeurs saisies (clé, modèle) : requête texte minimale, aucune image."""
        g = aimod.parse_global({**(body or {}), "enabled": True}, self.cfg.ai_base_url, self.cfg.ai_verify_tls)
        if g.provider == "local":
            return self.ai_test_local(g)
        if not g.api_key:
            return 400, {"error": "config"}
        t0 = time.monotonic()
        try:
            r = aimod.OneMinProvider(g.api_key, g.model, g.base_url, g.verify_tls).test()
        except aimod.AiError as e:
            return 200, {"ok": False, "code": e.code, "status": e.status}
        return 200, {"ok": True, "latency_ms": int((time.monotonic() - t0) * 1000), "model": g.model, "credit_used": r.credit_used, "credit_limit": r.credit_limit}

    def ai_test_local(self, g):
        """Test du modèle LOCAL : fichier présent, somme de contrôle exacte, réseau chargé, une analyse d'essai. Rien ne sort de la machine."""
        from . import localai
        models = os.environ.get("NVR_FACE_MODELS", "/opt/nvr/models")
        st = localai.model_status(models, verify=False).get(g.local_model, {})
        if not st.get("present"):
            return 200, {"ok": False, "code": "model", "reason": "absent"}
        t0 = time.monotonic()
        try:
            prov = localai.LocalProvider(models, g.local_model, g.local_conf)
            r = prov.test()
        except aimod.AiError as e:
            return 200, {"ok": False, "code": e.code, "reason": "altéré ou illisible"}
        return 200, {"ok": True, "latency_ms": int(json.loads(r.text).get("ms", 0)), "load_ms": int((time.monotonic() - t0) * 1000), "model": prov.label}

    def timeline_frame(self, body: dict):
        """Image d'un enregistrement à un instant donné (survol de la chronologie, instantané) : renvoie le chemin relatif d'un fichier en cache."""
        if not self.db:
            return 503, {"error": "enregistrement non configuré"}
        cid, w = int(body.get("camera", 0)), int(body.get("width", 0))
        if cid not in self.cams or w not in (0, 160, 320, 640):
            return 400, {"error": "paramètres invalides"}
        try:
            at = datetime.fromisoformat(str(body.get("at", "")).replace("Z", "+00:00"))
        except ValueError:
            return 400, {"error": "instant invalide"}
        if at.tzinfo is None:
            return 400, {"error": "instant sans fuseau"}
        rel = media.cached_frame(self.db, self.cfg.storage_root, cid, at.astimezone(timezone.utc), w, require_mount=self.cfg.require_mount)
        return (200, {"path": rel}) if rel else (404, {"error": "aucun enregistrement à cet instant"})

    def export_start(self, eid: int):
        if not self.exporter:
            return 503, {"error": "enregistrement non configuré"}
        return (202, {"ok": True}) if self.exporter.start(eid) else (404, {"error": "export introuvable ou déjà lancé"})

    def camera_frame(self, cid: int):
        if cid not in self.cams:
            return 404, {"error": "caméra inconnue"}
        jpg = self.g2.frame_jpeg(f"cam{cid}_sub")
        return (200, {"jpeg_b64": base64.b64encode(jpg).decode()}) if jpg else (502, {"error": "aucune image reçue"})

    def dispatch(self, method: str, path: str, body: dict):
        try:
            if method == "GET" and path == "/health":
                return self.health()
            if method == "GET" and path == "/rec/status":
                return 200, ({**self.rec.status(), "detection": self.motion.status(), "events": {**self.events.stats, "last_error": self.events.last_error},
                                  "modes": {cid: self.rec.effective_mode(cid) for cid in self.cams}, "event_recording": {**self.eventrec.stats, "last_error": self.eventrec.last_error}} if self.rec else {"error": "enregistrement non configuré (NVR_DB)"})
            if method == "POST" and path == "/scan":
                return self.scan_start(body)
            if method == "GET" and path.startswith("/scan/"):
                return self.scan_get(path[6:])
            if method == "POST" and path == "/probe":
                return self.probe(body)
            if method == "POST" and path == "/snapshot":
                return self.snapshot(body)
            if method == "POST" and path == "/sync":
                return self.sync(body)
            if path.startswith("/faces/"):
                return self.faces_api(method, path[len("/faces/"):], body)
            if method == "POST" and path == "/purge/all":
                return self.purge_all_start(body)
            if method == "GET" and path == "/purge/status":
                return 200, dict(self.purge_job)
            if path.startswith("/offsite/"):
                return self.offsite_api(method, path[len("/offsite/"):], body)
            if method == "POST" and path == "/ai/test":
                return self.ai_test(body)
            if method == "GET" and path == "/ai/status":
                return 200, (self.ai.status() if self.ai else {"enabled": False})
            if method == "POST" and path in ("/ldap/authenticate", "/ldap/lookup", "/ldap/find-by-mail", "/ldap/test"):
                return self.ldap(path, body)
            if method == "POST" and path == "/frame":
                return self.timeline_frame(body)
            m = re.match(r"^/export/(\d{1,9})$", path)
            if method == "POST" and m:
                return self.export_start(int(m.group(1)))
            m = re.match(r"^/light/(\d{1,6})/(info|light|siren)$", path)
            if m:
                return self.light_api(int(m.group(1)), m.group(2), method, body)
            m = re.match(r"^/ptz/(\d{1,6})/([a-z/]{2,16})$", path)
            if m:
                return self.ptz(int(m.group(1)), m.group(2), method, body)
            m = re.match(r"^/camera/(\d{1,6})/frame$", path)
            if method == "GET" and m:
                return self.camera_frame(int(m.group(1)))
            return 404, {"error": "not found"}
        except OnvifError as e:
            return 502, {"error": str(e)}
        except discovery.ScanRefused as e:
            return 400, {"error": str(e)}
        except (InvalidCamera, rtsp.ProbeError, ValueError, TypeError) as e:
            return 400, {"error": str(e)}
        except G2Error as e:
            return 503, {"error": str(e)}


def make_handler(service: Service):
    class Handler(BaseHTTPRequestHandler):
        server_version = "nvr-core"

        def log_message(self, *a):
            pass

        def _send(self, code: int, obj: dict):
            data = json.dumps(obj).encode()
            self.send_response(code)
            self.send_header("Content-Type", "application/json")
            self.send_header("Content-Length", str(len(data)))
            self.end_headers()
            self.wfile.write(data)

        def _handle(self, method: str):
            body = {}
            if method == "POST":
                n = int(self.headers.get("Content-Length") or 0)
                if n > MAX_BODY:
                    return self._send(413, {"error": "corps trop grand"})
                try:
                    body = json.loads(self.rfile.read(n) or b"{}")
                    if body == []:          # un corps vide sérialisé en liste par un client : traité comme {}
                        body = {}
                    if not isinstance(body, dict):
                        raise ValueError
                except ValueError:
                    return self._send(400, {"error": "JSON invalide"})
            self._send(*service.dispatch(method, self.path.split("?")[0], body))

        def do_GET(self):
            self._handle("GET")

        def do_POST(self):
            self._handle("POST")

    return Handler
