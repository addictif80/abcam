"""Export nocturne de la base et de la configuration (service nvr-dump, utilisateur dédié, lecture seule sur la base et sur /etc/nvr).

Dépose dans /var/lib/nvr/dumps :  nvr-AAAAMMJJ.sql  (base)  et  cfg-AAAAMMJJ.tar  (configuration et clés : /etc/nvr).
Ces fichiers sont ensuite repérés, CHIFFRÉS et envoyés hors site par nvr-core (offsite.scan_dumps). Localement on n'en garde que les derniers (3 par défaut) : ils contiennent des
secrets en clair, avec les mêmes droits que /etc/nvr (0640, groupe nvr-core), et ne s'accumulent pas.
"""
import os
import re
import shutil
import subprocess
import sys
import tarfile
from datetime import datetime, timezone
from pathlib import Path

KEEP = 3
NAME_RE = {"nvr": re.compile(r"nvr-\d{8}\.sql"), "cfg": re.compile(r"cfg-\d{8}\.tar")}


class DumpError(Exception):
    pass


def _mariadb_dump(dest: Path, db: str = "nvr") -> None:
    exe = shutil.which("mariadb-dump") or shutil.which("mysqldump")
    if not exe:
        raise DumpError("mariadb-dump absent")
    with dest.open("wb") as f:
        p = subprocess.run([exe, "--single-transaction", "--no-tablespaces", "--default-character-set=utf8mb4", "--routines", "--events", db], stdout=f, stderr=subprocess.PIPE, timeout=1800)
    if p.returncode != 0:
        raise DumpError("mariadb-dump a échoué : " + p.stderr.decode("utf-8", "replace")[:200])


def _tar_config(dest: Path, etc: Path) -> int:
    """Toute la configuration lisible par ce service (secrets, clés, réglages). Ce que le compte ne peut pas lire (clé TLS interne, regénérée par l'installation) est ignoré, sans erreur."""
    n = 0
    with tarfile.open(dest, "w") as t:
        for root, dirs, files in os.walk(etc, onerror=lambda e: None, followlinks=False):
            dirs.sort()
            for name in sorted(files):
                p = Path(root) / name
                if p.is_symlink() or not p.is_file():
                    continue
                try:
                    t.add(p, arcname=str(p.relative_to(etc.parent)), recursive=False)
                    n += 1
                except OSError:
                    continue
    return n


def run(dump_dir: str, etc: str = "/etc/nvr", keep: int = KEEP, now: datetime | None = None, dumper=_mariadb_dump) -> dict:
    d = Path(dump_dir)
    d.mkdir(parents=True, exist_ok=True)
    day = (now or datetime.now(timezone.utc)).strftime("%Y%m%d")
    out = {"sql": None, "cfg": None, "pruned": []}
    for kind, name, make in (("sql", f"nvr-{day}.sql", lambda p: dumper(p)), ("cfg", f"cfg-{day}.tar", lambda p: _tar_config(p, Path(etc)))):
        final, tmp = d / name, d / f".{name}.part"
        try:
            make(tmp)
            if tmp.stat().st_size == 0:
                raise DumpError(f"{name} vide")
            os.chmod(tmp, 0o640)            # lisible par le GROUPE du dossier (nvr-core) : le dossier est en setgid (2750), voir install.sh
            os.replace(tmp, final)
            out[kind] = name
        except BaseException:
            tmp.unlink(missing_ok=True)
            raise
    for key, rx in NAME_RE.items():
        files = sorted(p for p in d.iterdir() if rx.fullmatch(p.name))
        for old in files[:-keep] if keep > 0 else []:
            old.unlink()
            out["pruned"].append(old.name)
    return out


def main(argv=None) -> int:  # pragma: no cover — lancé par systemd
    dump_dir = os.environ.get("NVR_DUMP_DIR", "/var/lib/nvr/dumps")
    try:
        r = run(dump_dir, os.environ.get("NVR_ETC_DIR", "/etc/nvr"))
    except (DumpError, OSError, subprocess.TimeoutExpired) as e:
        print(f"nvr-dump : échec ({e})", file=sys.stderr)
        return 1
    print(f"nvr-dump : {r['sql']} et {r['cfg']} déposés ; {len(r['pruned'])} ancien(s) supprimé(s)")
    return 0


if __name__ == "__main__":
    sys.exit(main())
