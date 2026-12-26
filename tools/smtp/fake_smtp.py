#!/usr/bin/env python3
"""Serveur SMTP de TEST (aiosmtpd) : STARTTLS sur 127.0.0.1:2525 et TLS implicite sur 127.0.0.1:4650, certificat AUTO-SIGNÉ,
authentification obligatoire (mailer / mailpw). Chaque message reçu est ajouté en JSON (une ligne) au fichier --out.
Usage : fake_smtp.py --dir /tmp/x   (écrit /tmp/x/mails.jsonl et le certificat) ; s'arrête sur SIGTERM."""
import argparse
import asyncio
import json
import signal
import ssl
import subprocess
from email import message_from_bytes
from pathlib import Path

from aiosmtpd.controller import Controller
from aiosmtpd.smtp import AuthResult, LoginPassword


class Handler:
    def __init__(self, out: Path):
        self.out = out

    async def handle_DATA(self, server, session, envelope):
        msg = message_from_bytes(envelope.content)
        body = msg.get_payload(decode=True)
        self.out.open("a").write(json.dumps({"from": envelope.mail_from, "to": envelope.rcpt_tos, "subject": str(msg["Subject"]), "body": (body or b"").decode("utf-8", "replace"),
                                             "tls": bool(session.ssl), "user": session.auth_data.login.decode() if hasattr(session.auth_data, "login") else None}) + "\n")
        return "250 OK"


def authenticator(server, session, envelope, mechanism, auth_data):
    if isinstance(auth_data, LoginPassword) and auth_data.login == b"mailer" and auth_data.password == b"mailpw":
        return AuthResult(success=True)
    return AuthResult(success=False, handled=False)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--dir", required=True)
    a = ap.parse_args()
    d = Path(a.dir)
    d.mkdir(parents=True, exist_ok=True)
    if not (d / "k.pem").exists():
        subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-keyout", str(d / "k.pem"), "-out", str(d / "c.pem"), "-days", "2", "-subj", "/CN=smtp.test.local"], check=True, capture_output=True)
    ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    ctx.load_cert_chain(d / "c.pem", d / "k.pem")
    h = Handler(d / "mails.jsonl")
    common = dict(authenticator=authenticator, auth_required=True, auth_require_tls=True)
    starttls = Controller(h, hostname="127.0.0.1", port=2525, tls_context=ctx, require_starttls=True, **common)
    implicit = Controller(h, hostname="127.0.0.1", port=4650, ssl_context=ctx, authenticator=authenticator, auth_required=True, auth_require_tls=False)   # déjà en TLS dès la connexion
    starttls.start(); implicit.start()
    (d / "ready").write_text("1")
    stop = asyncio.Event()
    signal.signal(signal.SIGTERM, lambda *_: (starttls.stop(), implicit.stop(), (_ for _ in ()).throw(SystemExit(0))))
    try:
        signal.pause()
    except (KeyboardInterrupt, SystemExit):
        pass


if __name__ == "__main__":
    main()
