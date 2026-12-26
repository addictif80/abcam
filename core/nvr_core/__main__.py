"""Point d'entrée de nvr-core : API locale sur socket Unix (voir api.py)."""
import argparse
import os
import socketserver
import subprocess
import sys
from pathlib import Path

from .api import Config, Service, make_handler
from .go2rtc import detect_candidates, render_config

SOCKET = os.environ.get("NVR_CORE_SOCKET", "/run/nvr-core/core.sock")


class UnixHTTPServer(socketserver.ThreadingMixIn, socketserver.UnixStreamServer):
    daemon_threads = True

    def get_request(self):
        request, _ = super().get_request()
        return request, ("local", 0)


def init_go2rtc(path: str, unix_socket: str) -> None:
    out = subprocess.run(["ip", "-4", "-o", "addr"], capture_output=True, text=True, check=True).stdout
    Path(path).write_text(render_config({}, unix_socket, detect_candidates(out)))


def serve(service: Service | None = None, socket_path: str | None = None, patrols: bool = True) -> None:
    sock = Path(socket_path or SOCKET)
    sock.parent.mkdir(parents=True, exist_ok=True)
    if sock.exists():
        sock.unlink()
    old = os.umask(0o007)
    try:
        svc0 = service or Service(Config())
        srv = UnixHTTPServer(str(sock), make_handler(svc0))
    finally:
        os.umask(old)
    svc = svc0
    if patrols:
        import threading
        threading.Thread(target=svc.patrols.run_forever, args=(threading.Event(),), daemon=True, name="patrouilles").start()
        if svc.rec:
            threading.Thread(target=svc.rec.run_forever, args=(threading.Event(),), daemon=True, name="stockage").start()
    srv.serve_forever()


def main() -> int:
    import logging
    logging.basicConfig(level=logging.INFO, format="%(levelname)s %(name)s : %(message)s")   # visible dans « journalctl -u nvr-core »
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
