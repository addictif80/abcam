#!/usr/bin/env python3
"""Service de notification Web Push SIMULÉ (essais) : HTTPS (certificat auto-signé) sur 127.0.0.1:<port>, enregistre chaque requête reçue
(chemin, en-têtes, corps chiffré en base64) en JSON dans <dir>/pushes.jsonl. Chemins spéciaux : /gone/... → 410, /fail/... → 503, /refuse/... → 401, le reste → 201.
Usage : fake_push.py --dir /tmp/x --port 8443"""
import argparse
import base64
import json
import ssl
import subprocess
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--dir", required=True)
    ap.add_argument("--port", type=int, default=8443)
    a = ap.parse_args()
    d = Path(a.dir)
    d.mkdir(parents=True, exist_ok=True)
    if not (d / "k.pem").exists():
        subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-keyout", str(d / "k.pem"), "-out", str(d / "c.pem"), "-days", "2", "-subj", "/CN=push.test.local"], check=True, capture_output=True)
    out = d / "pushes.jsonl"

    class H(BaseHTTPRequestHandler):
        def setup(self):
            self.request.do_handshake()                       # poignée de main TLS dans le thread de la requête : une connexion bloquée ne bloque pas les autres
            super().setup()

        def log_message(self, *a):
            pass

        def do_POST(self):
            n = int(self.headers.get("Content-Length") or 0)
            body = self.rfile.read(n)
            out.open("a").write(json.dumps({"path": self.path, "headers": {k.lower(): v for k, v in self.headers.items()}, "body_b64": base64.b64encode(body).decode()}) + "\n")
            code = 410 if self.path.startswith("/gone/") else 503 if self.path.startswith("/fail/") else 401 if self.path.startswith("/refuse/") else 201
            self.send_response(code)
            self.send_header("Content-Length", "0")
            self.end_headers()

    ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    ctx.load_cert_chain(d / "c.pem", d / "k.pem")

    class Srv(ThreadingHTTPServer):
        daemon_threads = True

        def get_request(self):
            sock, addr = self.socket.accept()
            return ctx.wrap_socket(sock, server_side=True, do_handshake_on_connect=False), addr

    srv = Srv(("127.0.0.1", a.port), H)
    (d / "ready").write_text("1")
    srv.serve_forever()


if __name__ == "__main__":
    main()
