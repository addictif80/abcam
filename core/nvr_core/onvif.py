"""Client ONVIF minimal : GetDeviceInformation avec WS-Security (UsernameToken, PasswordDigest). XML analysé via defusedxml."""
import base64
import hashlib
import http.client
import os
from datetime import datetime, timezone

import defusedxml.ElementTree as ET
from defusedxml.common import DefusedXmlException

NS_ENV = "http://www.w3.org/2003/05/soap-envelope"
NS_DEV = "http://www.onvif.org/ver10/device/wsdl"


def _security(user: str, pwd: str) -> str:
    nonce = os.urandom(16)
    created = datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")
    digest = base64.b64encode(hashlib.sha1(nonce + created.encode() + pwd.encode()).digest()).decode()  # noqa: S324 — imposé par WS-Security
    return (
        '<Security xmlns="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-secext-1.0.xsd">'
        f'<UsernameToken><Username>{_esc(user)}</Username>'
        f'<Password Type="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-username-token-profile-1.0#PasswordDigest">{digest}</Password>'
        f'<Nonce EncodingType="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-soap-message-security-1.0#Base64Binary">{base64.b64encode(nonce).decode()}</Nonce>'
        f'<Created xmlns="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-utility-1.0.xsd">{created}</Created>'
        "</UsernameToken></Security>"
    )


def _esc(s: str) -> str:
    return s.replace("&", "&amp;").replace("<", "&lt;").replace(">", "&gt;").replace('"', "&quot;")


def get_device_information(ip: str, port: int, user: str, pwd: str, timeout: float = 4.0) -> dict | None:
    """@return {manufacturer, model, firmware, serial} ou None (injoignable / refusé). Une seule tentative."""
    body = f'<GetDeviceInformation xmlns="{NS_DEV}"/>'
    envelope = (f'<?xml version="1.0" encoding="UTF-8"?><s:Envelope xmlns:s="{NS_ENV}"><s:Header>{_security(user, pwd)}</s:Header>'
                f"<s:Body>{body}</s:Body></s:Envelope>")
    try:
        c = http.client.HTTPConnection(ip, int(port), timeout=timeout)
        c.request("POST", "/onvif/device_service", envelope.encode(), {"Content-Type": 'application/soap+xml; charset=utf-8'})
        r = c.getresponse()
        data = r.read(262144)
        c.close()
        if r.status != 200:
            return None
        root = ET.fromstring(data)
    except (OSError, http.client.HTTPException, ET.ParseError, DefusedXmlException):
        return None
    out = {}
    for el in root.iter():
        tag = el.tag.split("}")[-1]
        if tag in ("Manufacturer", "Model", "FirmwareVersion", "SerialNumber") and el.text:
            out[{"Manufacturer": "manufacturer", "Model": "model", "FirmwareVersion": "firmware", "SerialNumber": "serial"}[tag]] = el.text.strip()[:80]
    return out or None


# --- Client ONVIF complet (PTZ) ---------------------------------------------------------------------------------------
import re
import threading
from urllib.parse import urlparse

NS_MEDIA = "http://www.onvif.org/ver10/media/wsdl"
NS_PTZ = "http://www.onvif.org/ver20/ptz/wsdl"
NS_SCH = "http://www.onvif.org/ver10/schema"
TOKEN_RE = re.compile(r"^[A-Za-z0-9_.:-]{1,64}$")
NAME_RE = re.compile(r"^[^<>\x00-\x1f]{1,40}$")


class OnvifError(Exception):
    pass


def _local(tag: str) -> str:
    return tag.split("}")[-1]


class OnvifClient:
    """Une instance par caméra. Aucune URL fournie par la caméra n'est suivie vers un autre hôte (SSRF) : seul le CHEMIN
    des services annoncés est réutilisé, toujours sur l'adresse et le port configurés."""

    def __init__(self, ip: str, port: int, user: str, pwd: str, timeout: float = 5.0):
        self.ip, self.port, self.user, self.pwd, self.timeout = ip, int(port), user, pwd, timeout
        self.lock = threading.Lock()
        self._paths: dict[str, str] | None = None
        self._profile: str | None = None
        self._caps: dict | None = None
        self.last_raw: bytes = b""
        self.move_log: list[tuple[str, str]] = []
        self._move_variant: str | None = None
        self._wd = None

    def _soap(self, path: str, body: str, ns_decl: str = "") -> "xml.etree.ElementTree.Element":
        env = (f'<?xml version="1.0" encoding="UTF-8"?><s:Envelope xmlns:s="{NS_ENV}" xmlns:tt="{NS_SCH}" {ns_decl}>'
               f"<s:Header>{_security(self.user, self.pwd)}</s:Header><s:Body>{body}</s:Body></s:Envelope>")
        try:
            c = http.client.HTTPConnection(self.ip, self.port, timeout=self.timeout)
            c.request("POST", path, env.encode(), {"Content-Type": "application/soap+xml; charset=utf-8"})
            r = c.getresponse()
            data = r.read(1048576)
            c.close()
            self.last_raw = data            # pour le diagnostic (nvr_core.diag) ; jamais journalisé
            root = ET.fromstring(data)
        except (OSError, http.client.HTTPException, ET.ParseError, DefusedXmlException) as e:
            raise OnvifError(f"caméra injoignable ou réponse invalide ({type(e).__name__})") from e
        if r.status != 200:
            fault = next((e.text for e in root.iter() if _local(e.tag) in ("Text", "Reason") and e.text), "")
            raise OnvifError(f"refusé par la caméra ({r.status}) {fault[:80]}".strip())
        return root

    def services(self) -> dict[str, str]:
        if self._paths is None:
            paths = {"media": "/onvif/media_service", "ptz": "/onvif/ptz_service"}
            try:
                root = self._soap("/onvif/device_service", f'<tds:GetCapabilities xmlns:tds="{NS_DEV}"><tds:Category>All</tds:Category></tds:GetCapabilities>')
                for el in root.iter():
                    if _local(el.tag) in ("Media", "PTZ"):
                        xa = next((x.text for x in el if _local(x.tag) == "XAddr" and x.text), None)
                        u = urlparse(xa or "")
                        # même hôte et même port uniquement
                        if u.path and (u.hostname in (None, self.ip)) and (u.port in (None, self.port)):
                            paths[_local(el.tag).lower()] = u.path
            except OnvifError:
                pass
            self._paths = paths
        return self._paths

    def profile_token(self) -> str:
        if self._profile is None:
            root = self._soap(self.services()["media"], f'<trt:GetProfiles xmlns:trt="{NS_MEDIA}"/>')
            tokens = []
            for el in root.iter():
                if _local(el.tag) == "Profiles" and el.get("token"):
                    has_ptz = any(_local(c.tag) == "PTZConfiguration" for c in el)
                    tokens.append((has_ptz, el.get("token")))
            tokens.sort(key=lambda t: not t[0])  # profils avec PTZ d'abord
            if not tokens or not TOKEN_RE.match(tokens[0][1]):
                raise OnvifError("aucun profil ONVIF exploitable")
            self._profile = tokens[0][1]
        return self._profile

    def _ptz(self, body: str) -> "xml.etree.ElementTree.Element":
        return self._soap(self.services()["ptz"], body, f'xmlns:tptz="{NS_PTZ}"')

    def capabilities(self) -> dict:
        """@return {pan_tilt, zoom, presets, max_presets, home} — lu auprès de la caméra, jamais supposé.
        Un ÉCHEC n'est pas mémorisé (sinon une erreur passagère masquerait le PTZ jusqu'au redémarrage) : seule une réponse valide l'est."""
        if self._caps is None:
            caps = {"pan_tilt": False, "zoom": False, "presets": False, "max_presets": 0, "home": False}
            root = self._ptz("<tptz:GetNodes/>")          # lève OnvifError si la caméra ne répond pas
            for el in root.iter():
                t = _local(el.tag)
                if t == "ContinuousPanTiltVelocitySpace":
                    caps["pan_tilt"] = True
                elif t == "ContinuousZoomVelocitySpace":
                    caps["zoom"] = True
                elif t == "MaximumNumberOfPresets" and (el.text or "").strip().isdigit():
                    caps["max_presets"] = int(el.text)
                    caps["presets"] = caps["max_presets"] > 0
                elif t == "HomeSupported":
                    caps["home"] = (el.text or "").strip().lower() == "true"
            self._caps = caps
        return self._caps

    @staticmethod
    def _unit(v: float) -> float:
        return max(-1.0, min(1.0, float(v)))

    # Formulations équivalentes de ContinuousMove : certaines caméras (firmware léger) coupent la connexion quand la durée a une décimale
    # (« PT1.0S ») ou quand un attribut `space` est présent/absent. On essaie dans l'ordre et on mémorise celle qui est acceptée.
    MOVE_VARIANTS = ("int", "int_space", "none", "frac")   # « int » en premier : durée entière, acceptée par les Tapo (la décimale fait couper la connexion)
    SPACE_PT = "http://www.onvif.org/ver10/tptz/PanTiltSpaces/VelocityGenericSpace"
    SPACE_Z = "http://www.onvif.org/ver10/tptz/ZoomSpaces/VelocityGenericSpace"

    def _move_body(self, pan: float, tilt: float, zoom: float, secs: float, variant: str) -> str:
        sp_pt = f' space="{self.SPACE_PT}"' if variant == "int_space" else ""
        sp_z = f' space="{self.SPACE_Z}"' if variant == "int_space" else ""
        vel = ""
        if pan or tilt:
            vel += f'<tt:PanTilt x="{self._unit(pan):.3f}" y="{self._unit(tilt):.3f}"{sp_pt}/>'
        if zoom:
            vel += f'<tt:Zoom x="{self._unit(zoom):.3f}"{sp_z}/>'
        timeout = {"frac": f"<tptz:Timeout>PT{secs:.1f}S</tptz:Timeout>", "none": ""}.get(variant, f"<tptz:Timeout>PT{max(1, round(secs))}S</tptz:Timeout>")
        return (f"<tptz:ContinuousMove><tptz:ProfileToken>{self.profile_token()}</tptz:ProfileToken>"
                f"<tptz:Velocity>{vel}</tptz:Velocity>{timeout}</tptz:ContinuousMove>")

    def continuous_move(self, pan: float, tilt: float, zoom: float = 0.0, seconds: float = 1.0) -> None:
        """Mouvement borné dans le temps : si l'appelant disparaît, la caméra s'arrête d'elle-même après `seconds`
        (par la durée ONVIF si la caméra la supporte, sinon par un Stop différé armé ici)."""
        secs = max(0.2, min(5.0, float(seconds)))
        if not (pan or tilt or zoom):
            return self.stop()
        variants = (self._move_variant,) if getattr(self, "_move_variant", None) else self.MOVE_VARIANTS
        last: OnvifError | None = None
        saved, self.timeout = self.timeout, min(self.timeout, 2.5)   # tâtonnement : ne pas attendre 5 s par essai
        for v in variants:
            try:
                self._ptz(self._move_body(pan, tilt, zoom, secs, v))
                self._move_variant = v
                self.move_log.append((v, "ok"))
                break
            except OnvifError as e:
                self.move_log.append((v, str(e)))
                last = e
        else:
            self.timeout = saved
            raise last or OnvifError("mouvement refusé")
        self.timeout = saved
        self._arm_watchdog(secs if self._move_variant == "none" else None)

    def _arm_watchdog(self, secs: float | None) -> None:
        """Sans durée ONVIF, rien n'arrêterait la caméra si le navigateur disparaissait : on programme un Stop."""
        t = getattr(self, "_wd", None)
        if t:
            t.cancel()
        if secs is None:
            return
        def fire():
            try:
                self.stop()
            except OnvifError:
                pass
        self._wd = threading.Timer(secs + 0.3, fire)
        self._wd.daemon = True
        self._wd.start()

    def stop(self) -> None:
        if self._wd:
            self._wd.cancel()
        self._ptz(f"<tptz:Stop><tptz:ProfileToken>{self.profile_token()}</tptz:ProfileToken><tptz:PanTilt>true</tptz:PanTilt><tptz:Zoom>true</tptz:Zoom></tptz:Stop>")

    def position(self) -> dict:
        """Position PTZ actuelle (ONVIF GetStatus) : {pan, tilt, zoom} normalisés [-1, 1] (zoom [0, 1]) et `moving`. Lecture seule ; lève OnvifError si la caméra ne répond pas
        ou ne donne pas de position (certains modèles ne la renvoient pas : l'appelant n'affiche alors rien plutôt qu'une valeur inventée)."""
        root = self._ptz(f"<tptz:GetStatus><tptz:ProfileToken>{_esc(self.profile_token())}</tptz:ProfileToken></tptz:GetStatus>")
        out = {"pan": None, "tilt": None, "zoom": None, "moving": False}
        for el in root.iter():
            t = _local(el.tag)
            if t == "PanTilt" and el.get("x") is not None and out["pan"] is None:
                try:
                    out["pan"], out["tilt"] = max(-1.0, min(1.0, float(el.get("x")))), max(-1.0, min(1.0, float(el.get("y", 0))))
                except ValueError:
                    pass
            elif t == "Zoom" and el.get("x") is not None and out["zoom"] is None:
                try:
                    out["zoom"] = max(0.0, min(1.0, float(el.get("x"))))
                except ValueError:
                    pass
            elif t in ("PanTilt", "Zoom") and (el.text or "").strip().upper() == "MOVING":    # <MoveStatus><PanTilt>MOVING</PanTilt>…
                out["moving"] = True
        if out["pan"] is None:
            raise OnvifError("position indisponible")
        return out

    def presets(self) -> list[dict]:
        root = self._ptz(f"<tptz:GetPresets><tptz:ProfileToken>{self.profile_token()}</tptz:ProfileToken></tptz:GetPresets>")
        out = []
        for el in root.iter():
            if _local(el.tag) == "Preset" and el.get("token") and TOKEN_RE.match(el.get("token")):
                name = next((c.text for c in el if _local(c.tag) == "Name" and c.text), "")
                out.append({"token": el.get("token"), "name": name[:40]})
        return out

    def set_preset(self, name: str) -> str:
        if not NAME_RE.match(name):
            raise OnvifError("nom de position invalide")
        safe = _esc(name)
        root = self._ptz(f"<tptz:SetPreset><tptz:ProfileToken>{self.profile_token()}</tptz:ProfileToken><tptz:PresetName>{safe}</tptz:PresetName></tptz:SetPreset>")
        tok = next((e.text for e in root.iter() if _local(e.tag) == "PresetToken" and e.text), None)
        if not tok or not TOKEN_RE.match(tok.strip()):
            raise OnvifError("la caméra n'a pas renvoyé de position")
        return tok.strip()

    def goto_preset(self, token: str, speed: float | None = None) -> None:
        """Rejoint une position. La vitesse est facultative : si la caméra la refuse (certains firmwares coupent la connexion),
        on réessaie sans elle et on ne l'enverra plus (la patrouille fonctionne alors à la vitesse par défaut)."""
        if not TOKEN_RE.match(token):
            raise OnvifError("position invalide")
        base = f"<tptz:GotoPreset><tptz:ProfileToken>{self.profile_token()}</tptz:ProfileToken><tptz:PresetToken>{token}</tptz:PresetToken>%s</tptz:GotoPreset>"
        if speed is not None and getattr(self, "_speed_ok", True):
            v = max(0.05, min(1.0, float(speed)))
            zoom = '<tt:Zoom x="%.2f"/>' % v if self.capabilities().get("zoom") else ""
            sp = f'<tptz:Speed><tt:PanTilt x="{v:.2f}" y="{v:.2f}"/>{zoom}</tptz:Speed>'
            try:
                self._ptz(base % sp)
                return
            except OnvifError:
                self._speed_ok = False       # on retente sans vitesse ci-dessous ; l'échec réel (caméra morte) sera relevé par cet appel
        self._ptz(base % "")

    def remove_preset(self, token: str) -> None:
        if not TOKEN_RE.match(token):
            raise OnvifError("position invalide")
        self._ptz(f"<tptz:RemovePreset><tptz:ProfileToken>{self.profile_token()}</tptz:ProfileToken><tptz:PresetToken>{token}</tptz:PresetToken></tptz:RemovePreset>")

    def goto_home(self) -> None:
        self._ptz(f"<tptz:GotoHomePosition><tptz:ProfileToken>{self.profile_token()}</tptz:ProfileToken></tptz:GotoHomePosition>")

    def set_home(self) -> None:
        self._ptz(f"<tptz:SetHomePosition><tptz:ProfileToken>{self.profile_token()}</tptz:ProfileToken></tptz:SetHomePosition>")
