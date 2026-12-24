"""API locale de nvr-core (HTTP/JSON sur socket Unix, accès réservé au groupe du socket).
Aucune de ces routes n'est joignable depuis le réseau ; Laravel y accède après avoir contrôlé les droits de l'utilisateur."""
import base64
import ipaddress
import json
import os
import subprocess
import threading
import time
import uuid
from http.server import BaseHTTPRequestHandler
from pathlib import Path

from . import __version__, discovery, onvif, rtsp
from .g2api import G2Error, Go2rtc, Syncer
from .go2rtc import InvalidCamera, build_rtsp_url
from .storage import volume_ready

MAX_BODY = 262144


class Config:
    def __init__(self):
        self.storage_root = os.environ.get("NVR_STORAGE_ROOT", "/mnt/nvr")
        self.require_mount = os.environ.get("NVR_REQUIRE_MOUNT", "1") != "0"
        self.runtime_json = os.environ.get("NVR_RUNTIME_JSON", "/etc/nvr/runtime.json")
        self.go2rtc_sock = os.environ.get("NVR_GO2RTC_SOCKET", "/run/nvr/go2rtc.sock")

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
    def __init__(self, cfg: Config, scanner=default_scanner, g2: Go2rtc | None = None):
        self.cfg = cfg
        self.jobs = ScanJobs(scanner)
        self.g2 = g2 or Go2rtc(cfg.go2rtc_sock)
        self.syncer = Syncer(self.g2)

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
        return 200, self.syncer.sync(cams)

    def dispatch(self, method: str, path: str, body: dict):
        try:
            if method == "GET" and path == "/health":
                return self.health()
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
            return 404, {"error": "not found"}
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
