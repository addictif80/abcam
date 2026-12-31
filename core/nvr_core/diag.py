"""Diagnostic ONVIF d'une caméra : montre ce qu'elle répond réellement (services, profils, capacités PTZ).
Usage (en root sur la VM) :  /opt/nvr/venv/bin/python -m nvr_core.diag 192.168.1.118 [port-onvif]
Avec --light : sonde la lumière / le projecteur / la sirène par le protocole Tapo (lecture seule, aucune commande d'allumage).
Avec --backchannel : regarde (RTSP seulement, sans aucun protocole Tapo) si la caméra annonce un canal « retour » pour parler dans son haut-parleur (interphone).
Le compte caméra est demandé au clavier (jamais en argument ni dans l'historique du shell).
Par défaut AUCUNE commande de mouvement n'est envoyée. Avec --move : après confirmation, un très court mouvement (0,5 s) puis un arrêt,
et la réponse brute de la caméra (utile quand le joystick ne fait rien)."""
import getpass
import re
import sys

from .onvif import OnvifClient, OnvifError


def show(title: str, cl: OnvifClient, n: int = 1800) -> None:
    raw = cl.last_raw.decode("utf-8", "replace")
    raw = re.sub(r"(SerialNumber|HardwareId)>[^<]*<", r"\1>…<", raw)   # numéros de série masqués
    print(f"   réponse brute ({title}), {len(raw)} octets : {raw[:n]}{'…' if len(raw) > n else ''}")


def main() -> int:
    args = [a for a in sys.argv[1:] if not a.startswith("--")]
    move = "--move" in sys.argv
    light = "--light" in sys.argv
    backchannel = "--backchannel" in sys.argv
    if not args:
        print(__doc__)
        return 2
    ip, port = args[0], int(args[1]) if len(args) > 1 else 2020
    user = input("Compte caméra : ").strip()
    pwd = getpass.getpass("Mot de passe : ")
    if backchannel:
        from .rtsp import describe
        print("--- Canal « retour » (interphone) : RTSP seulement, une demande DESCRIBE par flux, aucun essai de mot de passe ---")
        found = False
        for path in ("stream1", "stream2"):
            r = describe(ip, 554, path, user, pwd, backchannel=True)
            if not r["ok"]:
                print(f"✘ {path} : réponse RTSP {r['status'] or 'aucune (port 554 injoignable ?)'}")
                continue
            bc = r.get("backchannel") or []
            found = found or bool(bc)
            print(f"✔ {path} : vidéo {r['video']}, micro de la caméra {r['audio'] or 'aucun'}, canal retour : " + (", ".join(f"{b['codec']}/{b['rate']}" for b in bc) if bc else "non annoncé"))
        print("Verdict : " + ("la caméra annonce un canal retour : l'interphone est possible sans protocole Tapo." if found else
              "aucun canal retour annoncé par RTSP : l'interphone de la caméra passe par le protocole propriétaire Tapo (mot de passe TP-Link), qui refuse déjà cette caméra."))
        if not (move or light):
            return 0
    cl = OnvifClient(ip, port, user, pwd)
    steps = [("services annoncés", lambda: cl.services()), ("profil média", lambda: cl.profile_token()),
             ("capacités PTZ (GetNodes)", lambda: cl.capabilities()), ("positions enregistrées", lambda: cl.presets())]
    for title, fn in steps:
        try:
            print(f"✔ {title} : {fn()}")
        except OnvifError as e:
            print(f"✘ {title} : {e}")
        show(title, cl)
    if light:
        print("--- Protocole Tapo (lecture seule) ---")
        t = None
        try:
            from pytapo import Tapo
        except Exception as e:  # noqa: BLE001
            print(f"✘ bibliothèque pytapo absente : {type(e).__name__}")
            Tapo = None
        if Tapo:
            def attempt(label, u, p, cloud=""):
                try:
                    return Tapo(ip, u, p, cloudPassword=cloud, redactConfidentialInformation=True, printWarnInformation=False)
                except Exception as e:  # noqa: BLE001
                    print(f"✘ {label} : {type(e).__name__} : {str(e)[:160].replace(p, '***').replace(cloud or '\0', '***')}")
                    return None
            t = attempt(f"connexion avec le compte caméra « {user} »", user, pwd)
            if t is None:
                print("   Certains micrologiciels exigent le compte « admin » avec le mot de passe de votre compte TP-Link (cloud), y compris pour le pilotage local.")
                cloud = getpass.getpass("   Mot de passe du compte TP-Link (laisser vide pour ignorer ; jamais affiché ni enregistré) : ")
                if cloud:
                    t = attempt("connexion « admin » + mot de passe TP-Link", "admin", cloud, cloud)
                    if t is not None:
                        print("✔ connexion réussie avec « admin » + mot de passe TP-Link : c'est ce mode qu'il faudra pour la lumière")
        if t is not None:
            for title, fn in (("lumière blanche (état forcé)", lambda: t.getForceWhitelampState()), ("projecteur (capacité)", lambda: t.getFloodlightCapability()),
                              ("veilleuse (état)", lambda: t.getNightlightStatus()), ("alarme / sirène (configuration)", lambda: t.getAlarmConfig()), ("lumière : configuration", lambda: t.getWhitelampConfig())):
                try:
                    print(f"✔ {title} : {str(fn())[:400]}")
                except Exception as e:  # noqa: BLE001
                    print(f"✘ {title} : {type(e).__name__} : {str(e)[:160]}")
    if move:
        if input("La caméra va bouger brièvement (0,5 s vers la droite puis arrêt). Continuer ? [o/N] ").strip().lower() != "o":
            return 0
        for title, fn in (("ContinuousMove pan=0.3 (essais automatiques)", lambda: cl.continuous_move(0.3, 0.0, 0.0, seconds=1.0)), ("Stop", lambda: cl.stop())):
            try:
                fn()
                print(f"✔ {title} accepté")
            except OnvifError as e:
                print(f"✘ {title} : {e}")
            show(title, cl, 1200)
            if title.startswith("ContinuousMove"):
                for variant, res in cl.move_log:
                    print(f"   essai « {variant} » : {res}")
                print(f"   formulation retenue : {cl._move_variant}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
