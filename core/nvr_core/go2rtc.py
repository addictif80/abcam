"""Rendu de la configuration go2rtc (JSON en ligne). Seules des sources RTSP construites ici sont possibles :
aucune chaîne libre (exec:, ffmpeg:, http:...) ne peut atteindre go2rtc."""
import ipaddress
import json
import re
from urllib.parse import quote

CAM_NAME_RE = re.compile(r"^cam[0-9]{1,6}_(main|sub)$")
RFC1918 = [ipaddress.ip_network(n) for n in ("10.0.0.0/8", "172.16.0.0/12", "192.168.0.0/16")]
PATH_RE = re.compile(r"^[A-Za-z0-9_./-]{1,64}$")

# Chemins de l'API exposés à Nginx (le reste n'existe pas pour les clients).
ALLOWED_API_PATHS = ["/api/ws", "/api/webrtc", "/api/streams", "/api/stream.mp4", "/api/frame.jpeg"]


class InvalidCamera(ValueError):
    pass


def stream_name(camera_id: int, kind: str) -> str:
    if kind not in ("main", "sub") or not (0 < int(camera_id) < 1_000_000):
        raise InvalidCamera("identifiant ou type de flux invalide")
    return f"cam{int(camera_id)}_{kind}"


def build_rtsp_url(ip: str, port: int, path: str, username: str, password: str) -> str:
    """URL RTSP avec identifiants encodés. L'IP doit être privée (jamais un hôte arbitraire)."""
    try:
        addr = ipaddress.ip_address(ip)
    except ValueError as e:
        raise InvalidCamera("IP invalide") from e
    if addr.version != 4 or not any(addr in n for n in RFC1918):
        raise InvalidCamera("l'IP d'une caméra doit être une IPv4 privée")
    if not (1 <= int(port) <= 65535):
        raise InvalidCamera("port invalide")
    if not PATH_RE.match(path) or ".." in path:
        raise InvalidCamera("chemin de flux invalide")
    if not username or "\n" in username + password or "\r" in username + password:
        raise InvalidCamera("identifiants invalides")
    u = quote(username, safe="")
    p = quote(password, safe="")
    return f"rtsp://{u}:{p}@{addr}:{int(port)}/{path.lstrip('/')}"


def render_config(streams: dict[str, str], unix_socket: str, candidates: list[str],
                  webrtc_port: int = 8555, rtsp_listen: str = "127.0.0.1:8554") -> str:
    """streams: {nom -> url RTSP}. Les noms et les URL sont revalidés."""
    clean: dict[str, list[str]] = {}
    for name, url in streams.items():
        if not CAM_NAME_RE.match(name):
            raise InvalidCamera(f"nom de flux refusé : {name}")
        if not url.startswith("rtsp://") or any(c in url for c in "\r\n \t{}"):
            raise InvalidCamera(f"source refusée pour {name}")
        clean[name] = [url]
    for c in candidates:
        ipaddress.ip_address(c)  # lève ValueError si invalide
    cfg = {
        "api": {
            "listen": "",  # OBLIGATOIRE : sans cela go2rtc ouvre quand même l'API TCP sur 0.0.0.0:1984
            "unix_listen": unix_socket,
            "allow_paths": ALLOWED_API_PATHS,
            "origin": "",
        },
        "rtsp": {"listen": rtsp_listen},
        "webrtc": {
            "listen": f":{int(webrtc_port)}",
            "candidates": [f"{c}:{int(webrtc_port)}" for c in candidates],
            "ice_servers": [],          # sans cela go2rtc contacte un serveur STUN public (Google) : ici tout reste sur le réseau local / Tailscale, candidats annoncés explicitement
        },
        "streams": clean,
        "log": {"level": "info", "format": "text"},
    }
    # JSON (YAML valide) commençant par « { » : go2rtc le prend comme configuration EN LIGNE, sans fichier. Il ne peut donc jamais
    # recopier un flux créé à chaud (avec ses identifiants) dans un fichier de configuration (« config file disabled »).
    return json.dumps(cfg, ensure_ascii=False)


def detect_candidates(ip_addr_output: str) -> list[str]:
    """Extrait les IPv4 privées/Tailscale de `ip -4 -o addr` : adresses annoncées comme candidats ICE WebRTC.
    Jamais d'IP publique ni de loopback (le port 8555 n'est pas exposé à Internet)."""
    tailscale = ipaddress.ip_network("100.64.0.0/10")
    found: list[str] = []
    for line in ip_addr_output.splitlines():
        m = re.search(r"\binet (\d+\.\d+\.\d+\.\d+)/", line)
        if not m:
            continue
        a = ipaddress.ip_address(m.group(1))
        if a.is_loopback or a.is_link_local:
            continue
        if (any(a in n for n in RFC1918) or a in tailscale) and m.group(1) not in found:
            found.append(m.group(1))
    return found
