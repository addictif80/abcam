"""Point d'entrée de nvr-core. Phase 0 : socket Unix de santé + garde-fou du volume.
(Les phases suivantes y ajoutent supervision FFmpeg, ONVIF, détection, purge.)"""
import argparse
import json
import os
import socketserver
import subprocess
import sys
from http.server import BaseHTTPRequestHandler
from pathlib import Path

from . import __version__
from .go2rtc import detect_candidates, render_config
from .storage import volume_ready

STORAGE_ROOT = os.environ.get("NVR_STORAGE_ROOT", "/mnt/nvr")
REQUIRE_MOUNT = os.environ.get("NVR_REQUIRE_MOUNT", "1") != "0"
SOCKET = os.environ.get("NVR_CORE_SOCKET", "/run/nvr-core/core.sock")


class UnixHTTPServer(socketserver.ThreadingMixIn, socketserver.UnixStreamServer):
    daemon_threads = True

    def get_request(self):
        request, _ = super().get_request()
        return request, ("local", 0)


class Handler(BaseHTTPRequestHandler):
    server_version = "nvr-core"

    def log_message(self, *a):  # pas de journal d'accès bruyant
        pass

    def do_GET(self):
        if self.path == "/health":
            body = json.dumps({"ok": True, "version": __version__, "storage_ready": volume_ready(STORAGE_ROOT, REQUIRE_MOUNT)}).encode()
            self.send_response(200)
        else:
            body, _ = b'{"error":"not found"}', None
            self.send_response(404)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)


def init_go2rtc(path: str, unix_socket: str) -> None:
    out = subprocess.run(["ip", "-4", "-o", "addr"], capture_output=True, text=True, check=True).stdout
    Path(path).write_text(render_config({}, unix_socket, detect_candidates(out)))


def serve() -> None:
    sock = Path(SOCKET)
    sock.parent.mkdir(parents=True, exist_ok=True)
    if sock.exists():
        sock.unlink()
    old = os.umask(0o007)
    try:
        srv = UnixHTTPServer(str(sock), Handler)
    finally:
        os.umask(old)
    srv.serve_forever()


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("--init-go2rtc", metavar="FICHIER")
    ap.add_argument("--go2rtc-socket", default="/run/nvr/go2rtc.sock")
    a = ap.parse_args()
    if a.init_go2rtc:
        init_go2rtc(a.init_go2rtc, a.go2rtc_socket)
        return 0
    serve()
    return 0


if __name__ == "__main__":
    sys.exit(main())
