"""Fausses caméras pour les tests : serveur RTSP (DESCRIBE + Digest), serveur ONVIF (WS-Security), répondeur WS-Discovery."""
import base64
import html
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


class FakePtzCamera:
    """Caméra ONVIF PTZ : GetCapabilities, GetProfiles, GetNodes, ContinuousMove, Stop, presets, home. Vérifie WS-Security."""

    def __init__(self, user="cam", pwd="secret", pan_tilt=True, zoom=True, max_presets=16, home=True, bad_xaddr_host=False, host="127.0.0.1", port=0, quirk=None):
        outer = self
        self.quirk = quirk
        self.state = {"moves": [], "stops": 0, "presets": {}, "next": 1, "home_goto": 0, "home_set": 0, "goto": [], "pos": {"pan": 0.0, "tilt": 0.0, "zoom": 0.0}, "moving": False, "no_status": False, "poses": {}}
        self.cfg = dict(pan_tilt=pan_tilt, zoom=zoom, max_presets=max_presets, home=home)
        self.log = []

        class H(http.server.BaseHTTPRequestHandler):
            def log_message(self, *a):
                pass

            def do_POST(self):
                body = self.rfile.read(int(self.headers["Content-Length"]))
                root = ET.fromstring(body)
                g = lambda t: next((e.text for e in root.iter() if e.tag.endswith("}" + t)), None)
                nonce, created, digest = base64.b64decode(g("Nonce")), g("Created"), g("Password")
                want = base64.b64encode(hashlib.sha1(nonce + created.encode() + pwd.encode()).digest()).decode()
                if g("Username") != user or digest != want:
                    self.send_response(400); self.end_headers(); return
                op = next(e for e in next(x for x in root if x.tag.endswith("Body"))).tag.split("}")[-1]
                outer.log.append((self.path, op))
                host = "evil.example.org" if bad_xaddr_host else f"127.0.0.1:{outer.port}"
                s = outer.state
                inner = ""
                if op == "GetCapabilities":
                    inner = (f'<tds:GetCapabilitiesResponse xmlns:tds="http://www.onvif.org/ver10/device/wsdl" xmlns:tt="http://www.onvif.org/ver10/schema"><tds:Capabilities>'
                             f"<tt:Media><tt:XAddr>http://{host}/onvif/media_service</tt:XAddr></tt:Media>"
                             f"<tt:PTZ><tt:XAddr>http://{host}/onvif/ptz_service</tt:XAddr></tt:PTZ></tds:Capabilities></tds:GetCapabilitiesResponse>")
                elif op == "GetProfiles":
                    inner = ('<trt:GetProfilesResponse xmlns:trt="http://www.onvif.org/ver10/media/wsdl" xmlns:tt="http://www.onvif.org/ver10/schema">'
                             '<trt:Profiles token="profile_nosuch"><tt:Name>x</tt:Name></trt:Profiles>'
                             '<trt:Profiles token="profile_1"><tt:Name>main</tt:Name><tt:PTZConfiguration token="ptzc"/></trt:Profiles></trt:GetProfilesResponse>')
                elif op == "GetNodes":
                    c = outer.cfg
                    sp = ""
                    if c["pan_tilt"]:
                        sp += "<tt:ContinuousPanTiltVelocitySpace/>"
                    if c["zoom"]:
                        sp += "<tt:ContinuousZoomVelocitySpace/>"
                    inner = (f'<tptz:GetNodesResponse xmlns:tptz="http://www.onvif.org/ver20/ptz/wsdl" xmlns:tt="http://www.onvif.org/ver10/schema"><tptz:PTZNode token="n">'
                             f"<tt:SupportedPTZSpaces>{sp}</tt:SupportedPTZSpaces><tt:MaximumNumberOfPresets>{c['max_presets']}</tt:MaximumNumberOfPresets>"
                             f"<tt:HomeSupported>{'true' if c['home'] else 'false'}</tt:HomeSupported></tptz:PTZNode></tptz:GetNodesResponse>")
                elif op == "ContinuousMove":
                    t = g("Timeout")
                    spaced = b'space="' in body
                    # Caprices simulés : la connexion est coupée sans réponse (comme la Tapo observée)
                    if (outer.quirk == "int_only" and (t is None or "." in t)) or (outer.quirk == "no_timeout" and t is not None) or (outer.quirk == "never" ) or (outer.quirk == "space_needed" and not spaced):
                        outer.state.setdefault("dropped", []).append(t)
                        self.close_connection = True
                        self.connection.close()
                        return
                    pt = next((e for e in root.iter() if e.tag.endswith("}PanTilt") and e.get("x") is not None), None)
                    zm = next((e for e in root.iter() if e.tag.endswith("}Zoom") and e.get("x") is not None), None)
                    s["moves"].append({"pan": float(pt.get("x")) if pt is not None else 0.0, "tilt": float(pt.get("y")) if pt is not None else 0.0,
                                       "zoom": float(zm.get("x")) if zm is not None else 0.0, "timeout": g("Timeout"), "profile": g("ProfileToken")})
                    mv = s["moves"][-1]
                    s["pos"]["pan"] = max(-1.0, min(1.0, s["pos"]["pan"] + mv["pan"] * 0.25)); s["pos"]["tilt"] = max(-1.0, min(1.0, s["pos"]["tilt"] + mv["tilt"] * 0.25))
                    s["moving"] = True
                    inner = '<tptz:ContinuousMoveResponse xmlns:tptz="http://www.onvif.org/ver20/ptz/wsdl"/>'
                elif op == "GetStatus":
                    if s["no_status"]:
                        self.send_response(500); self.end_headers(); return
                    p = s["pos"]
                    inner = (f'<tptz:GetStatusResponse xmlns:tptz="http://www.onvif.org/ver20/ptz/wsdl" xmlns:tt="http://www.onvif.org/ver10/schema"><tptz:PTZStatus><tt:Position>'
                             f'<tt:PanTilt x="{p["pan"]:.6f}" y="{p["tilt"]:.6f}" space="http://www.onvif.org/ver10/tptz/PanTiltSpaces/PositionGenericSpace"/>'
                             f'<tt:Zoom x="{p["zoom"]:.6f}" space="http://www.onvif.org/ver10/tptz/ZoomSpaces/PositionGenericSpace"/></tt:Position>'
                             f'<tt:MoveStatus><tt:PanTilt>{"MOVING" if s["moving"] else "IDLE"}</tt:PanTilt><tt:Zoom>IDLE</tt:Zoom></tt:MoveStatus></tptz:PTZStatus></tptz:GetStatusResponse>')
                elif op == "Stop":
                    s["moving"] = False
                    s["stops"] += 1
                    inner = '<tptz:StopResponse xmlns:tptz="http://www.onvif.org/ver20/ptz/wsdl"/>'
                elif op == "GetPresets":
                    ps = "".join(f'<tptz:Preset token="{t}"><tt:Name>{html.escape(n)}</tt:Name></tptz:Preset>' for t, n in s["presets"].items())
                    inner = f'<tptz:GetPresetsResponse xmlns:tptz="http://www.onvif.org/ver20/ptz/wsdl" xmlns:tt="http://www.onvif.org/ver10/schema">{ps}</tptz:GetPresetsResponse>'
                elif op == "SetPreset":
                    if len(s["presets"]) >= outer.cfg["max_presets"]:
                        self.send_response(500); self.end_headers(); self.wfile.write(b'<s:Envelope xmlns:s="http://www.w3.org/2003/05/soap-envelope"><s:Body><s:Fault><s:Reason><s:Text>too many presets</s:Text></s:Reason></s:Fault></s:Body></s:Envelope>'); return
                    tok = f"p{s['next']}"; s["next"] += 1; s["presets"][tok] = g("PresetName"); s["poses"][tok] = dict(s["pos"])
                    inner = f'<tptz:SetPresetResponse xmlns:tptz="http://www.onvif.org/ver20/ptz/wsdl"><tptz:PresetToken>{tok}</tptz:PresetToken></tptz:SetPresetResponse>'
                elif op == "GotoPreset":
                    if outer.quirk == "no_speed" and b"Speed" in body:
                        s.setdefault("dropped", []).append("speed")
                        self.close_connection = True
                        self.connection.close()
                        return
                    s["goto"].append(g("PresetToken"))
                    if g("PresetToken") in s["poses"]:
                        s["pos"] = dict(s["poses"][g("PresetToken")])
                    inner = '<tptz:GotoPresetResponse xmlns:tptz="http://www.onvif.org/ver20/ptz/wsdl"/>'
                elif op == "RemovePreset":
                    s["presets"].pop(g("PresetToken"), None)
                    inner = '<tptz:RemovePresetResponse xmlns:tptz="http://www.onvif.org/ver20/ptz/wsdl"/>'
                elif op == "GotoHomePosition":
                    s["home_goto"] += 1
                    inner = '<tptz:GotoHomePositionResponse xmlns:tptz="http://www.onvif.org/ver20/ptz/wsdl"/>'
                elif op == "SetHomePosition":
                    s["home_set"] += 1
                    inner = '<tptz:SetHomePositionResponse xmlns:tptz="http://www.onvif.org/ver20/ptz/wsdl"/>'
                else:
                    self.send_response(400); self.end_headers(); return
                resp = f'<?xml version="1.0"?><s:Envelope xmlns:s="http://www.w3.org/2003/05/soap-envelope"><s:Body>{inner}</s:Body></s:Envelope>'.encode()
                self.send_response(200)
                self.send_header("Content-Length", str(len(resp)))
                self.end_headers()
                self.wfile.write(resp)

        self.srv = http.server.ThreadingHTTPServer((host, port), H)
        self.port = self.srv.server_address[1]
        threading.Thread(target=self.srv.serve_forever, daemon=True).start()

    def close(self):
        self.srv.shutdown()
        self.srv.server_close()
