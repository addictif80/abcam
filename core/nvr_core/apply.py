"""Assistant root (nvr-apply) : applique la demande déposée par l'assistant web.

Le processus web (sans droits) dépose /var/lib/nvr/pending/apply.json ; une unité systemd .path
déclenche ce programme en root. Il REVALIDE tout (il ne fait pas confiance au fichier), puis écrit
la liste des proxys de confiance de Nginx et la configuration runtime lue par nvr-core."""
import ipaddress
import json
import os
import re
import shutil
import sys
import tempfile
from pathlib import Path

DOMAIN_RE = re.compile(r"^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$")
PRIVATE_V4 = [ipaddress.ip_network(n) for n in ("10.0.0.0/8", "172.16.0.0/12", "192.168.0.0/16")]


class InvalidRequest(ValueError):
    pass


def _net(value: str) -> ipaddress.IPv4Network:
    try:
        n = ipaddress.ip_network(value, strict=False)
    except ValueError as e:
        raise InvalidRequest(f"réseau invalide : {value!r}") from e
    if n.version != 4:
        raise InvalidRequest("IPv4 uniquement")
    return n


def validate(req: dict) -> dict:
    domain = str(req.get("domain", "")).lower()
    if not DOMAIN_RE.match(domain):
        raise InvalidRequest("domaine invalide")
    proxies = [str(_net(p)) for p in req.get("trusted_proxies", [])]
    if not proxies:
        raise InvalidRequest("au moins un proxy de confiance est requis")
    if any(ipaddress.ip_network(p).prefixlen < 16 for p in proxies):
        raise InvalidRequest("proxy de confiance trop large (minimum /16)")
    subnets = []
    for s in req.get("scan_subnets", []):
        n = _net(s)
        if n.prefixlen < 16 or not any(n.subnet_of(p) for p in PRIVATE_V4):
            raise InvalidRequest(f"sous-réseau non autorisé : {s}")
        subnets.append(str(n))
    if not subnets:
        raise InvalidRequest("au moins un sous-réseau est requis")
    return {"domain": domain, "trusted_proxies": proxies, "scan_subnets": subnets}


def render_nginx_trusted(proxies: list[str]) -> str:
    lines = ["# Généré par nvr-apply — ne pas modifier à la main."]
    lines += [f"set_real_ip_from {p};" for p in proxies]
    lines += ["real_ip_header X-Forwarded-For;", "real_ip_recursive on;"]
    return "\n".join(lines) + "\n"


def render_f2b_ignoreip(proxies: list[str]) -> str:
    """Adresses jamais bannies par fail2ban : derrière un proxy inverse, TOUS les visiteurs externes arrivent avec l'adresse du proxy."""
    return "# Généré par nvr-apply — ne pas modifier à la main.\n[nvr-auth]\nignoreip = 127.0.0.1/8 ::1 " + " ".join(proxies) + "\n"


def _atomic_write(path: Path, content: str, mode: int) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    fd, tmp = tempfile.mkstemp(dir=path.parent)
    with os.fdopen(fd, "w") as f:
        f.write(content)
    os.chmod(tmp, mode)
    os.replace(tmp, path)


def apply(request_file: Path, nginx_conf: Path, runtime_json: Path, reload_cmd: list[str] | None = None, f2b_ignoreip: Path | None = None) -> dict:
    data = validate(json.loads(request_file.read_text()))
    _atomic_write(nginx_conf, render_nginx_trusted(data["trusted_proxies"]), 0o644)
    _atomic_write(runtime_json, json.dumps(data, indent=2), 0o640)
    if f2b_ignoreip is not None:
        _atomic_write(f2b_ignoreip, render_f2b_ignoreip(data["trusted_proxies"]), 0o644)
    try:  # lisible par nvr-core et nvr-web (groupe des secrets), pas par les autres
        shutil.chown(runtime_json, group="nvr-secrets")
    except (LookupError, PermissionError, OSError):
        pass
    request_file.unlink()
    if reload_cmd:
        import subprocess
        subprocess.run(["/usr/sbin/nginx", "-t"], check=True)
        subprocess.run(reload_cmd, check=True)
        if f2b_ignoreip is not None:                       # le filtre de bannissement tient compte des nouveaux proxys ; un échec ici ne doit pas défaire le reste
            subprocess.run(["/usr/bin/fail2ban-client", "reload", "nvr-auth"], check=False, timeout=30)
    return data


def main() -> int:
    try:
        apply(Path("/var/lib/nvr/pending/apply.json"), Path("/etc/nginx/nvr-trusted-proxies.conf"),
              Path("/etc/nvr/runtime.json"), ["/usr/bin/systemctl", "reload", "nginx"], Path("/etc/fail2ban/jail.d/nvr-ignoreip.local"))
    except (InvalidRequest, json.JSONDecodeError, FileNotFoundError) as e:
        print(f"nvr-apply : demande refusée : {e}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
