"""Sonde RTSP minimale (DESCRIBE) pour détecter les flux d'une caméra et leurs codecs.
Une seule tentative par chemin, avec les seuls identifiants fournis par l'utilisateur : jamais d'essai de mots de passe."""
import hashlib
import re
import socket
from base64 import b64encode

PATH_RE = re.compile(r"^[A-Za-z0-9_./-]{1,64}$")


class ProbeError(Exception):
    pass


def _md5(s: str) -> str:
    return hashlib.md5(s.encode()).hexdigest()  # noqa: S324 — imposé par RTSP Digest, pas un usage de sécurité


def _recv_response(sock: socket.socket) -> tuple[int, dict[str, str], str]:
    buf = b""
    while b"\r\n\r\n" not in buf:
        chunk = sock.recv(4096)
        if not chunk:
            break
        buf += chunk
        if len(buf) > 65536:
            raise ProbeError("réponse RTSP trop grande")
    head, _, body = buf.partition(b"\r\n\r\n")
    lines = head.decode("latin-1").split("\r\n")
    m = re.match(r"RTSP/1\.0 (\d{3})", lines[0])
    if not m:
        raise ProbeError("réponse RTSP invalide")
    headers = {}
    for ln in lines[1:]:
        if ":" in ln:
            k, v = ln.split(":", 1)
            headers[k.strip().lower()] = v.strip()
    need = int(headers.get("content-length", "0") or 0)
    while len(body) < min(need, 65536):
        chunk = sock.recv(4096)
        if not chunk:
            break
        body += chunk
    return int(m.group(1)), headers, body.decode("latin-1")


def _digest_header(challenge: str, method: str, uri: str, user: str, pwd: str) -> str:
    p = dict(re.findall(r'(\w+)="?([^",]*)"?', challenge))
    realm, nonce = p.get("realm", ""), p.get("nonce", "")
    ha1, ha2 = _md5(f"{user}:{realm}:{pwd}"), _md5(f"{method}:{uri}")
    if "auth" in p.get("qop", ""):
        nc, cnonce = "00000001", _md5(nonce)[:16]
        resp = _md5(f"{ha1}:{nonce}:{nc}:{cnonce}:auth:{ha2}")
        extra = f', qop=auth, nc={nc}, cnonce="{cnonce}"'
    else:
        resp = _md5(f"{ha1}:{nonce}:{ha2}")
        extra = ""
    return f'Digest username="{user}", realm="{realm}", nonce="{nonce}", uri="{uri}", response="{resp}"{extra}'


def parse_sdp(sdp: str) -> dict:
    video = audio = None
    media = None
    for ln in sdp.splitlines():
        if ln.startswith("m="):
            media = ln[2:].split()[0]
        m = re.match(r"a=rtpmap:\d+ ([A-Za-z0-9_.-]+)/", ln)
        if m and media == "video" and not video:
            video = m.group(1).upper()
        if m and media == "audio" and not audio:
            audio = m.group(1).upper()
    return {"video": video, "audio": audio}


def describe(ip: str, port: int, path: str, user: str, pwd: str, timeout: float = 4.0) -> dict:
    """@return {status, ok, video, audio} ; status = code RTSP (200, 401, 404...) ou 0 si injoignable."""
    if not PATH_RE.match(path) or ".." in path:
        raise ProbeError("chemin invalide")
    uri = f"rtsp://{ip}:{int(port)}/{path.lstrip('/')}"
    try:
        with socket.create_connection((ip, int(port)), timeout=timeout) as s:
            s.settimeout(timeout)
            def send(cseq: int, auth: str = "") -> tuple[int, dict, str]:
                req = f"DESCRIBE {uri} RTSP/1.0\r\nCSeq: {cseq}\r\nAccept: application/sdp\r\nUser-Agent: nvr-probe\r\n{auth}\r\n"
                s.sendall(req.encode())
                return _recv_response(s)

            status, headers, body = send(1)
            if status == 401 and user:
                ch = headers.get("www-authenticate", "")
                if ch.lower().startswith("digest"):
                    auth = f"Authorization: {_digest_header(ch, 'DESCRIBE', uri, user, pwd)}\r\n"
                else:
                    auth = f"Authorization: Basic {b64encode(f'{user}:{pwd}'.encode()).decode()}\r\n"
                status, headers, body = send(2, auth)
            codecs = parse_sdp(body) if status == 200 else {"video": None, "audio": None}
            return {"status": status, "ok": status == 200, **codecs}
    except (OSError, ProbeError):
        return {"status": 0, "ok": False, "video": None, "audio": None}
