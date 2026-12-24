"""Fausses caméras pour les tests : serveur RTSP (DESCRIBE + Digest), serveur ONVIF (WS-Security), répondeur WS-Discovery."""
import base64
import hashlib
import http.server
import re
import socket
import socketserver
import threading

import defusedxml.ElementTree as ET

SDP = "v=0\r\nm=video 0 RTP/AVP 96\r\na=rtpmap:96 H264/90000\r\nm=audio 0 RTP/AVP 8\r\na=rtpmap:8 PCMA/8000\r\n"
SDP_H265 = "v=0\r\nm=video 0 RTP/AVP 96\r\na=rtpmap:96 H265/90000\r\n"


def md5(s):
    return hashlib.md5(s.encode()).hexdigest()


class FakeRtsp:
    def __init__(self, user="cam", pwd="secret", paths=("stream1", "stream2"), h265=("stream1",)):
        self.user, self.pwd, self.paths, self.h265 = user, pwd, paths, h265
        self.requests = []
        outer = self

        class H(socketserver.BaseRequestHandler):
            def handle(self):
                nonce = "abc123nonce"
                while True:
                    data = b""
                    while b"\r\n\r\n" not in data:
                        c = self.request.recv(4096)
                        if not c:
                            return
                        data += c
                    text = data.decode()
                    first = text.split("\r\n")[0]
                    m = re.match(r"DESCRIBE rtsp://[^/]+/(\S+) RTSP/1.0", first)
                    cseq = re.search(r"CSeq: (\d+)", text).group(1)
                    outer.requests.append(text)
                    if not m:
                        self.request.sendall(f"RTSP/1.0 400 Bad Request\r\nCSeq: {cseq}\r\n\r\n".encode())
                        continue
                    path = m.group(1)
                    if path not in outer.paths:
                        self.request.sendall(f"RTSP/1.0 404 Not Found\r\nCSeq: {cseq}\r\n\r\n".encode())
                        continue
                    am = re.search(r'Authorization: Digest (.*)', text)
                    ok = False
                    if am:
                        p = dict(re.findall(r'(\w+)="([^"]*)"', am.group(1)))
                        ha1, ha2 = md5(f"{p['username']}:Tapo:{outer.pwd}"), md5(f"DESCRIBE:{p['uri']}")
                        ok = p["username"] == outer.user and p["response"] == md5(f"{ha1}:{nonce}:{ha2}")
                    if not ok:
                        self.request.sendall(f'RTSP/1.0 401 Unauthorized\r\nCSeq: {cseq}\r\nWWW-Authenticate: Digest realm="Tapo", nonce="{nonce}"\r\n\r\n'.encode())
                        continue
                    sdp = SDP_H265 if path in outer.h265 else SDP
                    self.request.sendall(f"RTSP/1.0 200 OK\r\nCSeq: {cseq}\r\nContent-Type: application/sdp\r\nContent-Length: {len(sdp)}\r\n\r\n{sdp}".encode())

        class S(socketserver.ThreadingTCPServer):
            allow_reuse_address = True
            daemon_threads = True

        self.srv = S(("127.0.0.1", 0), H)
        self.port = self.srv.server_address[1]
        threading.Thread(target=self.srv.serve_forever, daemon=True).start()

    def close(self):
        self.srv.shutdown()
        self.srv.server_close()


class FakeOnvif:
    def __init__(self, user="cam", pwd="secret"):
        outer = self
        self.calls = 0

        class H(http.server.BaseHTTPRequestHandler):
            def log_message(self, *a):
                pass

            def do_POST(self):
                outer.calls += 1
                body = self.rfile.read(int(self.headers["Content-Length"]))
                root = ET.fromstring(body)
                g = lambda t: next((e.text for e in root.iter() if e.tag.endswith("}" + t)), None)
                nonce, created, digest = base64.b64decode(g("Nonce")), g("Created"), g("Password")
                want = base64.b64encode(hashlib.sha1(nonce + created.encode() + pwd.encode()).digest()).decode()
                if g("Username") != user or digest != want:
                    self.send_response(400)
                    self.end_headers()
                    return
                resp = ('<?xml version="1.0"?><s:Envelope xmlns:s="http://www.w3.org/2003/05/soap-envelope"><s:Body>'
                        '<tds:GetDeviceInformationResponse xmlns:tds="http://www.onvif.org/ver10/device/wsdl">'
                        "<tds:Manufacturer>tp-link</tds:Manufacturer><tds:Model>Tapo C520WS</tds:Model>"
                        "<tds:FirmwareVersion>1.2.3</tds:FirmwareVersion><tds:SerialNumber>SN123</tds:SerialNumber>"
                        "</tds:GetDeviceInformationResponse></s:Body></s:Envelope>").encode()
                self.send_response(200)
                self.send_header("Content-Type", "application/soap+xml")
                self.send_header("Content-Length", str(len(resp)))
                self.end_headers()
                self.wfile.write(resp)

        self.srv = http.server.ThreadingHTTPServer(("127.0.0.1", 0), H)
        self.port = self.srv.server_address[1]
        threading.Thread(target=self.srv.serve_forever, daemon=True).start()

    def close(self):
        self.srv.shutdown()
        self.srv.server_close()


def wsd_response(ip="192.168.1.21", port=2020):
    return (f'<?xml version="1.0"?><s:Envelope xmlns:s="http://www.w3.org/2003/05/soap-envelope" xmlns:a="http://schemas.xmlsoap.org/ws/2004/08/addressing" '
            f'xmlns:d="http://schemas.xmlsoap.org/ws/2005/04/discovery"><s:Body><d:ProbeMatches><d:ProbeMatch>'
            f"<a:EndpointReference><a:Address>urn:uuid:11111111-2222-3333-4444-555555555555</a:Address></a:EndpointReference>"
            f"<d:Types>dn:NetworkVideoTransmitter</d:Types><d:Scopes>onvif://www.onvif.org/name/Tapo_C520WS onvif://www.onvif.org/hardware/C520WS "
            f"onvif://www.onvif.org/location/country/china</d:Scopes><d:XAddrs>http://{ip}:{port}/onvif/device_service</d:XAddrs>"
            f"</d:ProbeMatch></d:ProbeMatches></s:Body></s:Envelope>").encode()


class FakeWsd:
    """Répondeur UDP unicast (le multicast n'est pas fiable en conteneur de test)."""

    def __init__(self, announce_ip="127.0.0.1", port=2020):
        self.sock = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
        self.sock.bind(("127.0.0.1", 0))
        self.addr = self.sock.getsockname()
        self.announce = (announce_ip, port)
        self.received = []
        threading.Thread(target=self._run, daemon=True).start()

    def _run(self):
        while True:
            try:
                data, a = self.sock.recvfrom(65535)
            except OSError:
                return
            self.received.append(data)
            self.sock.sendto(wsd_response(*self.announce), a)

    def close(self):
        self.sock.close()
