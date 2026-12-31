"""Canal « retour » (interphone) annoncé par la caméra dans sa réponse DESCRIBE : lecture du SDP, et demande RTSP complète contre une fausse caméra RTSP."""
import socket
import threading

from nvr_core.rtsp import describe, parse_backchannel

SDP_AVEC = """v=0
o=- 0 0 IN IP4 192.168.1.20
s=Session
t=0 0
m=video 0 RTP/AVP 96
a=rtpmap:96 H264/90000
a=control:track1
m=audio 0 RTP/AVP 8
a=rtpmap:8 PCMA/8000
a=recvonly
a=control:track2
m=audio 0 RTP/AVP 8
a=rtpmap:8 PCMA/8000
a=sendonly
a=control:track3
"""
SDP_SANS = SDP_AVEC.split("m=audio 0 RTP/AVP 8\na=rtpmap:8 PCMA/8000\na=sendonly")[0]


def test_lecture_du_canal_retour():
    assert parse_backchannel(SDP_AVEC) == [{"codec": "PCMA", "rate": 8000, "control": "track3"}]       # le micro de la caméra (recvonly) n'est PAS un canal retour
    assert parse_backchannel(SDP_SANS) == []
    assert parse_backchannel("") == [] and parse_backchannel("m=video 0 RTP/AVP 96\na=sendonly\n") == []   # une vidéo « sendonly » n'est pas un interphone


def serveur(sdp, seen):
    s = socket.socket(); s.bind(("127.0.0.1", 0)); s.listen(2)

    def run():
        c, _ = s.accept()
        req = c.recv(4096).decode()
        seen.append(req)
        body = sdp.encode()
        c.sendall(b"RTSP/1.0 200 OK\r\nCSeq: 1\r\nContent-Type: application/sdp\r\nContent-Length: " + str(len(body)).encode() + b"\r\n\r\n" + body)
        c.close(); s.close()
    threading.Thread(target=run, daemon=True).start()
    return s.getsockname()[1]


def test_demande_rtsp_avec_le_canal_retour():
    seen: list[str] = []
    r = describe("127.0.0.1", serveur(SDP_AVEC, seen), "stream1", "", "", backchannel=True)
    assert r["ok"] and r["video"] == "H264" and r["audio"] == "PCMA" and r["backchannel"] == [{"codec": "PCMA", "rate": 8000, "control": "track3"}]
    assert "Require: www.onvif.org/ver20/backchannel" in seen[0] and seen[0].startswith("DESCRIBE rtsp://127.0.0.1:")


def test_sans_demande_pas_d_en_tete_ni_de_champ():
    seen: list[str] = []
    r = describe("127.0.0.1", serveur(SDP_AVEC, seen), "stream1", "", "")
    assert "backchannel" not in r and "Require:" not in seen[0]                                         # comportement d'origine inchangé
    r = describe("127.0.0.1", 1, "stream1", "", "", backchannel=True)                                   # caméra injoignable
    assert r == {"status": 0, "ok": False, "video": None, "audio": None, "backchannel": []}
