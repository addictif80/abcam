"""Découverte de caméras : WS-Discovery ONVIF + balayage TCP des ports 554/2020, uniquement sur les sous-réseaux
privés autorisés par l'administrateur (revalidés ici : le service ne fait pas confiance à l'appelant)."""
import asyncio
import ipaddress
import re
import socket
import time
import uuid

import defusedxml.ElementTree as ET
from defusedxml.common import DefusedXmlException

WSD_ADDR = ("239.255.255.250", 3702)
RFC1918 = [ipaddress.ip_network(n) for n in ("10.0.0.0/8", "172.16.0.0/12", "192.168.0.0/16")]
MAX_HOSTS = 4096          # /20 au maximum par recherche
PORTS = (554, 2020)

PROBE = (
    '<?xml version="1.0" encoding="UTF-8"?>'
    '<e:Envelope xmlns:e="http://www.w3.org/2003/05/soap-envelope" xmlns:w="http://schemas.xmlsoap.org/ws/2004/08/addressing" '
    'xmlns:d="http://schemas.xmlsoap.org/ws/2005/04/discovery" xmlns:dn="http://www.onvif.org/ver10/network/wsdl">'
    "<e:Header><w:MessageID>uuid:{mid}</w:MessageID><w:To>urn:schemas-xmlsoap-org:ws:2005:04:discovery</w:To>"
    "<w:Action>http://schemas.xmlsoap.org/ws/2005/04/discovery/Probe</w:Action></e:Header>"
    "<e:Body><d:Probe><d:Types>dn:NetworkVideoTransmitter</d:Types></d:Probe></e:Body></e:Envelope>"
)


class ScanRefused(ValueError):
    pass


def validate_subnets(requested: list[str], allowed: list[str]) -> list[ipaddress.IPv4Network]:
    """Chaque sous-réseau doit être RFC 1918, contenu dans un sous-réseau autorisé, et le total borné."""
    allowed_nets = [ipaddress.ip_network(a, strict=False) for a in allowed]
    out, total = [], 0
    for r in requested:
        try:
            n = ipaddress.ip_network(r, strict=False)
        except ValueError as e:
            raise ScanRefused(f"sous-réseau invalide : {r}") from e
        if n.version != 4 or not any(n.subnet_of(p) for p in RFC1918):
            raise ScanRefused(f"sous-réseau non privé : {r}")
        if not any(n.subnet_of(a) for a in allowed_nets):
            raise ScanRefused(f"sous-réseau non autorisé par l'administrateur : {r}")
        total += n.num_addresses
        out.append(n)
    if not out:
        raise ScanRefused("aucun sous-réseau à explorer")
    if total > MAX_HOSTS:
        raise ScanRefused(f"trop d'adresses ({total} > {MAX_HOSTS})")
    return out


def parse_probe_match(xml: bytes) -> dict | None:
    try:
        root = ET.fromstring(xml)
    except (ET.ParseError, DefusedXmlException):  # XML hostile (entités, DTD) : ignoré, jamais interprété
        return None
    xaddrs, scopes, urn = "", "", ""
    for el in root.iter():
        tag = el.tag.split("}")[-1]
        if tag == "XAddrs" and el.text:
            xaddrs = el.text
        elif tag == "Scopes" and el.text:
            scopes = el.text
        elif tag == "Address" and el.text and el.text.startswith("urn:uuid:"):
            urn = el.text
    ip = port = None
    for u in xaddrs.split():
        m = re.match(r"^https?://(\d{1,3}(?:\.\d{1,3}){3})(?::(\d+))?/", u)
        if m:
            ip, port = m.group(1), int(m.group(2) or 80)
            break
    if not ip:
        return None
    hints = {}
    for sc in scopes.split():
        m = re.match(r"^onvif://www\.onvif\.org/(name|hardware|location)/(.+)$", sc)
        if m:
            hints[m.group(1)] = re.sub(r"[^\w .+-]", "", m.group(2).replace("%20", " "))[:60]
    return {"ip": ip, "onvif_port": port, "urn": urn, "hint_name": hints.get("name"), "hint_model": hints.get("hardware") or hints.get("name")}


def ws_discovery(bind_ips: list[str], timeout: float = 3.0, target=WSD_ADDR) -> list[dict]:
    """Envoie un Probe WS-Discovery depuis chaque IP locale donnée et collecte les réponses."""
    found: dict[str, dict] = {}
    for bip in bind_ips:
        s = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
        try:
            s.setsockopt(socket.IPPROTO_IP, socket.IP_MULTICAST_TTL, 2)
            s.bind((bip, 0))
            s.setsockopt(socket.IPPROTO_IP, socket.IP_MULTICAST_IF, socket.inet_aton(bip))
            s.settimeout(0.5)
            s.sendto(PROBE.format(mid=uuid.uuid4()).encode(), target)
            end = time.time() + timeout
            while time.time() < end:
                try:
                    data, addr = s.recvfrom(65535)
                except socket.timeout:
                    continue
                m = parse_probe_match(data)
                # L'IP annoncée doit être la source du paquet (pas de redirection vers une autre machine).
                if m and m["ip"] == addr[0]:
                    found[m["ip"]] = m
        except OSError:
            continue
        finally:
            s.close()
    return list(found.values())


async def _check(ip: str, port: int, sem: asyncio.Semaphore, timeout: float) -> bool:
    async with sem:
        try:
            _, w = await asyncio.wait_for(asyncio.open_connection(ip, port), timeout)
            w.close()
            return True
        except (OSError, asyncio.TimeoutError):
            return False


async def _scan_ports(hosts: list[str], ports, timeout: float, concurrency: int, progress=None) -> dict[str, list[int]]:
    sem = asyncio.Semaphore(concurrency)
    result: dict[str, list[int]] = {}
    done = 0

    async def one(ip, port):
        nonlocal done
        ok = await _check(ip, port, sem, timeout)
        done += 1
        if progress and done % 64 == 0:
            progress(done, len(hosts) * len(ports))
        if ok:
            result.setdefault(ip, []).append(port)

    await asyncio.gather(*(one(ip, p) for ip in hosts for p in ports))
    return {k: sorted(v) for k, v in result.items()}


def port_scan(nets: list[ipaddress.IPv4Network], ports=PORTS, timeout: float = 0.6, concurrency: int = 256, progress=None) -> dict[str, list[int]]:
    hosts = [str(h) for n in nets for h in (n.hosts() if n.prefixlen < 31 else n)]
    return asyncio.run(_scan_ports(hosts, ports, timeout, concurrency, progress))


def read_arp(path: str = "/proc/net/arp") -> dict[str, str]:
    """ip -> MAC (minuscules) depuis la table ARP du noyau, sans commande externe."""
    out = {}
    try:
        with open(path) as f:
            next(f, None)
            for ln in f:
                p = ln.split()
                mac = p[3].lower() if len(p) >= 4 else ""
                if re.match(r"^([0-9a-f]{2}:){5}[0-9a-f]{2}$", mac) and mac != "00:00:00:00:00:00":
                    out[p[0]] = mac
    except OSError:
        pass
    return out


def merge(wsd: list[dict], ports: dict[str, list[int]], arp: dict[str, str]) -> list[dict]:
    items: dict[str, dict] = {}
    for w in wsd:
        items[w["ip"]] = {"ip": w["ip"], "onvif": True, "onvif_port": w["onvif_port"], "rtsp": False, "hint_model": w["hint_model"], "hint_name": w["hint_name"], "via": ["wsd"]}
    for ip, ps in ports.items():
        it = items.setdefault(ip, {"ip": ip, "onvif": False, "onvif_port": 2020, "rtsp": False, "hint_model": None, "hint_name": None, "via": []})
        it["rtsp"] = it["rtsp"] or 554 in ps
        if 2020 in ps:
            it["onvif"], it["onvif_port"] = True, 2020
        it["via"].append("ports")
    for ip, it in items.items():
        it["mac"] = arp.get(ip)
    return sorted(items.values(), key=lambda i: tuple(int(x) for x in i["ip"].split(".")))


def local_ips_in(nets: list[ipaddress.IPv4Network], ip_addr_output: str) -> list[str]:
    ips = []
    for line in ip_addr_output.splitlines():
        m = re.search(r"\binet (\d+\.\d+\.\d+\.\d+)/", line)
        if m and any(ipaddress.ip_address(m.group(1)) in n for n in nets) and m.group(1) not in ips:
            ips.append(m.group(1))
    return ips
