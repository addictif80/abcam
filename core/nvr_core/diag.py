"""Diagnostic ONVIF d'une caméra : montre ce qu'elle répond réellement (services, profils, capacités PTZ).
Usage (en root sur la VM) :  /opt/nvr/venv/bin/python -m nvr_core.diag 192.168.1.118 [port-onvif]
Le compte caméra est demandé au clavier (jamais en argument ni dans l'historique du shell). Aucune commande de mouvement n'est envoyée."""
import getpass
import re
import sys

from .onvif import OnvifClient, OnvifError


def show(title: str, cl: OnvifClient, n: int = 1800) -> None:
    raw = cl.last_raw.decode("utf-8", "replace")
    raw = re.sub(r"(SerialNumber|HardwareId)>[^<]*<", r"\1>…<", raw)   # numéros de série masqués
    print(f"   réponse brute ({title}), {len(raw)} octets : {raw[:n]}{'…' if len(raw) > n else ''}")


def main() -> int:
    if len(sys.argv) < 2:
        print(__doc__)
        return 2
    ip, port = sys.argv[1], int(sys.argv[2]) if len(sys.argv) > 2 else 2020
    user = input("Compte caméra : ").strip()
    pwd = getpass.getpass("Mot de passe : ")
    cl = OnvifClient(ip, port, user, pwd)
    steps = [("services annoncés", lambda: cl.services()), ("profil média", lambda: cl.profile_token()),
             ("capacités PTZ (GetNodes)", lambda: cl.capabilities()), ("positions enregistrées", lambda: cl.presets())]
    for title, fn in steps:
        try:
            print(f"✔ {title} : {fn()}")
        except OnvifError as e:
            print(f"✘ {title} : {e}")
        show(title, cl)
    return 0


if __name__ == "__main__":
    sys.exit(main())
