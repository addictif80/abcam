"""Client de l'API go2rtc par socket Unix. Les flux caméras sont créés À CHAUD (jamais écrits dans la configuration).

Note : go2rtc tente de recopier un flux créé par PUT dans son fichier de configuration. Ce fichier est en lecture seule pour le
service (ReadOnlyPaths) : l'écriture échoue (réponse 400) mais le flux existe bel et bien en mémoire. On vérifie donc la
présence du flux au lieu de se fier au code de retour, et l'on garde le fichier inscriptible par personne."""
import http.client
import json
import re
import socket
import urllib.parse

from .go2rtc import CAM_NAME_RE, InvalidCamera, build_rtsp_url, stream_name

PROBE_NAME_RE = re.compile(r"^probe_[a-f0-9]{16}$")


class G2Error(RuntimeError):
    pass


class _UnixConn(http.client.HTTPConnection):
    def __init__(self, path: str, timeout: float = 8.0):
        super().__init__("localhost", timeout=timeout)
        self._path = path

    def connect(self):
        self.sock = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
        self.sock.settimeout(self.timeout)
        self.sock.connect(self._path)


class Go2rtc:
    def __init__(self, sock_path: str):
        self.sock_path = sock_path

    def _req(self, method: str, path: str, query: dict | None = None, timeout: float = 8.0) -> tuple[int, bytes]:
        qs = ("?" + urllib.parse.urlencode(query)) if query else ""
        try:
            c = _UnixConn(self.sock_path, timeout)
            c.request(method, path + qs)
            r = c.getresponse()
            data = r.read(8 * 1024 * 1024)
            c.close()
            return r.status, data
        except OSError as e:
            raise G2Error(f"go2rtc injoignable : {e}") from e

    def names(self) -> set[str]:
        st, data = self._req("GET", "/api/streams")
        if st != 200:
            raise G2Error(f"liste des flux refusée ({st})")
        return set(json.loads(data or b"{}").keys())

    def put(self, name: str, url: str) -> None:
        if not (CAM_NAME_RE.match(name) or PROBE_NAME_RE.match(name)):
            raise InvalidCamera("nom de flux refusé")
        if not url.startswith("rtsp://"):
            raise InvalidCamera("seules les sources rtsp:// sont autorisées")
        self._req("PUT", "/api/streams", {"name": name, "src": url})
        if name not in self.names():
            raise G2Error(f"flux {name} non créé")

    def delete(self, name: str) -> None:
        self._req("DELETE", "/api/streams", {"src": name})

    def frame_jpeg(self, name: str, timeout: float = 15.0) -> bytes | None:
        st, data = self._req("GET", "/api/frame.jpeg", {"src": name}, timeout)
        return data if st == 200 and data[:2] == b"\xff\xd8" else None


def desired_streams(cameras: list[dict]) -> dict[str, str]:
    """cameras : [{id, ip, rtsp_port, stream_main_path, stream_sub_path, username, password, enabled}] -> {nom: url}.
    Une caméra invalide est ignorée (journalisée par l'appelant), jamais d'exception qui bloque les autres."""
    out: dict[str, str] = {}
    for c in cameras:
        if not c.get("enabled", True):
            continue
        try:
            for kind, key in (("main", "stream_main_path"), ("sub", "stream_sub_path")):
                out[stream_name(c["id"], kind)] = build_rtsp_url(c["ip"], c["rtsp_port"], c[key], c["username"], c["password"])
        except (InvalidCamera, KeyError, ValueError, TypeError):
            out.pop(stream_name(c.get("id", 0), "main") if isinstance(c.get("id"), int) else "", None)
            continue
    return out


class Syncer:
    """Réconcilie go2rtc avec la liste voulue ; survit à un redémarrage de go2rtc (comparaison avec l'état réel)."""

    def __init__(self, api: Go2rtc):
        self.api = api
        self.applied: dict[str, str] = {}

    def sync(self, cameras: list[dict]) -> dict:
        want = desired_streams(cameras)
        try:
            live = self.api.names()
        except G2Error:
            raise
        added = updated = removed = 0
        for name in sorted(n for n in live if CAM_NAME_RE.match(n) and n not in want):
            self.api.delete(name)
            self.applied.pop(name, None)
            removed += 1
        for name, url in want.items():
            if name in live and self.applied.get(name) == url:
                continue
            if name in live:
                self.api.delete(name)
                updated += 1
            else:
                added += 1
            self.api.put(name, url)
            self.applied[name] = url
        return {"added": added, "updated": updated, "removed": removed, "streams": len(want)}
