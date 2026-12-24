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
