#!/usr/bin/env python3
"""Simulateur du service root nvr-update pour l'essai de bout en bout (vrai dépôt Git, vrais fichiers d'état, installation et santé simulées).
  upd_service.py setup  <dossier>     crée origine + copie installée (v0.1.0 installée ; v0.2.0 et v0.3.0 publiées, la v0.3.0 échoue à l'installation)
  upd_service.py check  <dossier>     exécute la vérification
  upd_service.py run    <dossier>     traite la demande déposée par le panneau (comme le ferait nvr-update.path)"""
import importlib.machinery
import importlib.util
import os
import subprocess
import sys
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
loader = importlib.machinery.SourceFileLoader("nvr_update", str(ROOT / "deploy" / "nvr-update"))
spec = importlib.util.spec_from_loader("nvr_update", loader)
U = importlib.util.module_from_spec(spec)
loader.exec_module(U)
ENV = {**os.environ, "GIT_AUTHOR_NAME": "t", "GIT_AUTHOR_EMAIL": "t@example.org", "GIT_COMMITTER_NAME": "t", "GIT_COMMITTER_EMAIL": "t@example.org", "GIT_CONFIG_GLOBAL": "/dev/null"}
INSTALL = '#!/usr/bin/env bash\n[ -f "$(dirname "$0")/FAIL_INSTALL" ] && { echo "installation simulée : échec"; exit 1; }\nsleep "$(cat "$(dirname "$0")/../install_delay" 2>/dev/null || echo 0)"\nexit 0\n'


def g(cwd, *a):
    subprocess.run(["git", "-c", "protocol.file.allow=always", *a], cwd=cwd, env=ENV, check=True, capture_output=True)


def updater(d: Path) -> "U.Updater":
    cfg = {"src": str(d / "src"), "state": os.environ["NVR_UPDATE_STATE_DIR"], "req": os.environ["NVR_UPDATE_REQ_DIR"], "log": str(d / "update.log"), "backups": str(d / "bk"),
           "git_extra": ["-c", "protocol.file.allow=always"], "health_wait": 2, "web_user": "nobody-nvr"}
    mig = {"n": 5}
    hooks = {"dump": lambda dest: (dest.parent.mkdir(parents=True, exist_ok=True), dest.write_bytes(b"dump")), "health": lambda: [], "migrations_count": lambda: mig["n"], "rollback_migrations": lambda n: None,
             "restore": lambda p: None, "poll": 0, "min_interval": 0, "trusted_uid": os.getuid(), "min_free": 1}
    return U.Updater(cfg, hooks)


def main() -> int:
    cmd, d = sys.argv[1], Path(sys.argv[2])
    if cmd == "setup":
        origin, work = d / "origin.git", d / "work"
        subprocess.run(["git", "init", "-q", "--bare", "-b", "main", str(origin)], check=True)
        g(d, "clone", "-q", str(origin), str(work)); g(work, "checkout", "-q", "-b", "main")

        def release(v, notes, fail=False):
            (work / "install.sh").write_text(INSTALL); (work / "VERSION").write_text(v)
            (work / "FAIL_INSTALL").write_text("1") if fail else (work / "FAIL_INSTALL").unlink(missing_ok=True)
            g(work, "add", "-A"); g(work, "commit", "-q", "-m", f"Version {v}"); g(work, "tag", "-a", v, "-m", notes); g(work, "push", "-q", "origin", "main", "--tags")
        release("v0.1.0", "Première version")
        g(d, "clone", "-q", str(origin), str(d / "src")); g(d / "src", "checkout", "-q", "--detach", "v0.1.0")
        release("v0.2.0", "Corrections importantes\n- le PTZ répond plus vite\n- <b>texte</b> jamais interprété")
        return 0
    if cmd == "publish-bad":
        work = d / "work"
        (work / "install.sh").write_text(INSTALL); (work / "VERSION").write_text("v0.3.0"); (work / "FAIL_INSTALL").write_text("1")
        g(work, "add", "-A"); g(work, "commit", "-q", "-m", "Version v0.3.0"); g(work, "tag", "-a", "v0.3.0", "-m", "Version qui échoue à l'installation"); g(work, "push", "-q", "origin", "main", "--tags")
        return 0
    up = updater(d)
    if cmd == "check":
        up.check()
    elif cmd == "run":
        (d / "install_delay").write_text(os.environ.get("NVR_SIM_INSTALL_S", "0"))              # durée de l'installation simulée (l'environnement du script d'installation est volontairement minimal)
        up.run_request()
    return 0


if __name__ == "__main__":
    sys.exit(main())
