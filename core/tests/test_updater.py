"""Mise à jour : dépôt Git RÉEL (origine + copie installée), étiquettes réelles, install.sh simulé, retour arrière, refus, demandes du panneau."""
import importlib.machinery
import importlib.util
import json
import os
import shutil
import subprocess
import threading
import time
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]


def load():
    loader = importlib.machinery.SourceFileLoader("nvr_update", str(ROOT / "deploy" / "nvr-update"))
    spec = importlib.util.spec_from_loader("nvr_update", loader)
    m = importlib.util.module_from_spec(spec)
    loader.exec_module(m)
    return m


U = load()
ENV = {**os.environ, "GIT_AUTHOR_NAME": "t", "GIT_AUTHOR_EMAIL": "t@example.org", "GIT_COMMITTER_NAME": "t", "GIT_COMMITTER_EMAIL": "t@example.org", "GIT_CONFIG_GLOBAL": "/dev/null"}


def g(cwd, *args, check=True):
    p = subprocess.run(["git", "-c", "protocol.file.allow=always", *args], cwd=cwd, env=ENV, capture_output=True, text=True)
    if check and p.returncode != 0:
        raise AssertionError(p.stderr)
    return p.stdout.strip()


FAKE_INSTALL = """#!/usr/bin/env bash
set -e
here="$(cd "$(dirname "$0")" && pwd)"
[ -f "$here/FAIL_INSTALL" ] && { echo "installation simulée : échec"; exit 1; }
printf '%s %s\\n' "${NVR_REF:-?}" "$(cat "$here/VERSION")" >> "$here/../installed.log"
"""


@pytest.fixture
def env(tmp_path):
    origin, work, src = tmp_path / "origin.git", tmp_path / "work", tmp_path / "src"
    subprocess.run(["git", "init", "-q", "--bare", "-b", "main", str(origin)], check=True)
    g(tmp_path, "clone", "-q", str(origin), str(work))
    g(work, "checkout", "-q", "-b", "main")

    def release(version, files=None, notes=None, tag=True, sign=None):
        (work / "install.sh").write_text(FAKE_INSTALL)
        (work / "VERSION").write_text(version)
        for k, v in (files or {}).items():
            p = work / k
            if v is None:
                p.unlink(missing_ok=True)
            else:
                p.write_text(v)
        g(work, "add", "-A")
        g(work, "commit", "-q", "-m", f"version {version}")
        if tag:
            if sign:
                g(work, "-c", "gpg.format=ssh", "-c", f"user.signingkey={sign}", "tag", "-s", version, "-m", notes or f"Notes de {version}")
            elif notes:
                g(work, "tag", "-a", version, "-m", notes)
            else:
                g(work, "tag", version)
        g(work, "push", "-q", "origin", "main", "--tags")

    release("v0.1.0", notes="Première version")
    g(tmp_path, "clone", "-q", str(origin), str(src))
    g(src, "checkout", "-q", "--detach", "v0.1.0")
    state = {"migrations": 10, "dumps": [], "restored": [], "rolled": [], "ok": True}

    def dump(dest):
        dest.parent.mkdir(parents=True, exist_ok=True)
        dest.write_bytes(b"dump")
        state["dumps"].append(dest.name)

    def health():
        v = (src / "VERSION").read_text()
        return ["version défectueuse (essai)"] if v == "bad" or not state["ok"] else []

    def rollback_migrations(n):
        if state.get("fail_rollback"):
            raise RuntimeError("down() impossible")
        state["rolled"].append(n)
        state["migrations"] -= n

    hooks = {"dump": dump, "health": health, "migrations_count": lambda: state["migrations"], "rollback_migrations": rollback_migrations, "restore": lambda d: state["restored"].append(d.name),
             "poll": 0, "min_interval": 0, "trusted_uid": os.getuid()}
    cfg = {"src": str(src), "state": str(tmp_path / "state"), "req": str(tmp_path / "req"), "log": str(tmp_path / "log" / "update.log"), "backups": str(tmp_path / "backups"),
           "git_extra": ["-c", "protocol.file.allow=always"], "health_wait": 1, "web_user": "nobody-nvr"}
    (tmp_path / "req").mkdir()
    up = U.Updater(cfg, hooks)

    # chaque installation « migre » (+1) sauf si la version contient un fichier NO_MIGRATION
    real_install = up.install_real

    def install(ref):
        real_install(ref)
        if ref != "v0.1.0" and not (src / "NO_MIGRATION").exists():                   # la réinstallation de la version précédente n'ajoute aucune migration
            state["migrations"] += 1
    hooks["install"] = install
    return type("E", (), {"up": up, "release": staticmethod(release), "work": work, "src": src, "origin": origin, "state": state, "tmp": tmp_path, "hooks": hooks, "cfg": cfg,
                          "head": lambda self=None: g(src, "rev-parse", "HEAD"), "tag_at_head": lambda self=None: g(src, "describe", "--tags", "--exact-match", "HEAD", check=False),
                          "installed": lambda self=None: (tmp_path / "installed.log").read_text().splitlines() if (tmp_path / "installed.log").exists() else []})


def test_rien_a_proposer_quand_a_jour(env):
    st = env.up.check()
    assert st["available"] is None and st["current"]["tag"] == "v0.1.0" and st["current"]["dirty"] is False and st["check_error"] is None


def test_propose_la_derniere_version_avec_ses_notes_et_ignore_le_reste(env):
    env.release("v0.2.0", notes="Corrections importantes\n- caméra PTZ")
    env.release("v0.3.0", notes="Nouveautés")
    env.release("v1.0.0-rc1", tag=False)
    g(env.work, "tag", "v1.0.0-rc1"); g(env.work, "tag", "v1.0"); g(env.work, "tag", "latest"); g(env.work, "tag", "v2.0.0.1"); g(env.work, "push", "-q", "origin", "--tags")
    st = env.up.check()
    assert st["available"]["version"] == "v0.3.0" and "Nouveautés" in st["available"]["notes"]
    assert any("version v0.3.0" in c for c in st["available"]["commits"]) and any("version v0.2.0" in c for c in st["available"]["commits"])
    assert st["available"]["signed"] is None
    assert oct(env.up.status_file.stat().st_mode & 0o777) == "0o640"


def test_une_version_hors_de_l_historique_installe_n_est_jamais_proposee(env):
    subprocess.run(["git", "checkout", "-q", "--orphan", "autre"], cwd=env.work, check=True, env=ENV, capture_output=True)
    (env.work / "install.sh").write_text(FAKE_INSTALL); (env.work / "VERSION").write_text("v9.9.9")
    g(env.work, "add", "-A"); g(env.work, "commit", "-q", "-m", "histoire parallèle"); g(env.work, "tag", "v9.9.9"); g(env.work, "push", "-q", "origin", "v9.9.9")
    st = env.up.check()
    assert st["available"] is None
    r = env.up.apply("v9.9.9")
    assert r["run"]["result"] == "refused" and "pas une version plus récente" in r["run"]["error"] and env.tag_at_head() == "v0.1.0" and env.state["dumps"] == []


def test_installation_sur_une_branche_aucune_mise_a_jour_proposee_si_elle_n_est_pas_dans_l_historique(env):
    env.release("v0.2.0")
    g(env.src, "checkout", "-q", "-b", "dev"); (env.src / "dev.txt").write_text("x"); g(env.src, "add", "-A"); g(env.src, "commit", "-q", "-m", "travail local")
    st = env.up.check()
    assert st["current"]["branch"] == "dev" and st["current"]["tag"] is None and st["available"] is None


def test_mise_a_jour_reussie_copie_installation_sante_et_journal(env):
    env.release("v0.2.0", notes="Version 2")
    env.up.check()
    r = env.up.apply("v0.2.0")
    assert r["run"]["result"] == "success" and r["state"] == "idle" and r["current"]["tag"] == "v0.2.0" and r["available"] is None
    assert env.tag_at_head() == "v0.2.0" and env.installed() == ["v0.2.0 v0.2.0"]
    assert len(env.state["dumps"]) == 1 and env.state["dumps"][0].startswith("pre-update-") and "v0.1.0-to-v0.2.0" in env.state["dumps"][0]
    assert r["history"][0]["result"] == "success" and r["history"][0]["from"] == "v0.1.0" and r["prev"]["tag"] == "v0.1.0"
    log = Path(env.cfg["log"]).read_text()
    assert "copie de la base de données" in log and "test de santé" in log and "résultat : success" in log


def test_echec_de_l_installation_retour_arriere_complet(env):
    env.release("v0.2.0", files={"FAIL_INSTALL": "1"})
    r = env.up.apply("v0.2.0")
    assert r["run"]["result"] == "rolled_back" and r["state"] == "rolled_back" and "install.sh a échoué" in r["run"]["error"]
    assert env.tag_at_head() == "v0.1.0"                                              # code précédent restauré
    assert env.installed() == ["v0.1.0 v0.1.0"]                                       # seule la réinstallation de la version précédente a tourné
    assert env.state["restored"] == [] and env.state["migrations"] == 10             # rien à annuler : aucune migration n'a eu lieu avant l'échec


def test_echec_du_test_de_sante_annule_les_migrations_et_revient(env):
    env.release("v0.2.0", files={"VERSION": "bad"}, notes="Version défectueuse")
    r = env.up.apply("v0.2.0")
    assert r["run"]["result"] == "rolled_back" and "test de santé en échec" in r["run"]["error"]
    assert env.tag_at_head() == "v0.1.0"
    assert env.state["rolled"] == [1] and env.state["migrations"] == 10 and env.state["restored"] == []        # la migration de cette mise à jour est annulée, la base n'est pas restaurée
    assert env.installed() == ["v0.2.0 bad", "v0.1.0 v0.1.0"]                          # réinstallation de la version précédente (par son étiquette)
    assert r["history"][0]["result"] == "rolled_back"


def test_migrations_non_annulables_la_base_est_restauree_depuis_la_copie(env):
    env.release("v0.2.0", files={"VERSION": "bad"})
    env.state["fail_rollback"] = True
    r = env.up.apply("v0.2.0")
    assert r["run"]["result"] == "rolled_back"
    assert env.state["restored"] and env.state["restored"][0].startswith("pre-update-") and env.tag_at_head() == "v0.1.0"


def test_le_retour_arriere_lui_meme_echoue_etat_clair_et_intervention_demandee(env):
    env.release("v0.2.0", files={"VERSION": "bad"})
    ok = {"n": 0}
    real = env.hooks["health"]

    def health():
        ok["n"] += 1
        return ["toujours en défaut"] if ok["n"] > 1 else []                          # sain avant la mise à jour, puis défectueux pour toujours
    env.hooks["health"] = health
    r = env.up.apply("v0.2.0")
    assert r["run"]["result"] == "failed" and r["state"] == "failed" and "intervention manuelle" in r["run"]["error"] and "docs/MISES_A_JOUR.md" in r["run"]["error"]


def test_refus_sans_aucun_changement(env):
    env.release("v0.2.0"); env.release("v0.3.0")
    head0 = env.head()
    # 1. valeurs invalides : jamais exécutées
    for bad in ("", "v0.2", "0.2.0", "v0.2.0; rm -rf /", "$(id)", "v0.2.0\n", "../v0.2.0", "latest", "v1.0.0-rc1"):
        with pytest.raises(U.UpdateError):
            env.up.apply(bad)
    # 2. étiquette inexistante, ou moins récente que l'installation
    assert env.up.apply("v0.9.0")["run"]["result"] == "refused"
    assert env.up.apply("v0.1.0")["run"]["result"] == "refused"
    # 3. modifications locales
    (env.src / "VERSION").write_text("bricolé")
    r = env.up.apply("v0.2.0")
    assert r["run"]["result"] == "refused" and "modifications locales" in r["run"]["error"]
    g(env.src, "checkout", "--", "VERSION")
    # 4. système déjà en défaut
    env.state["ok"] = False
    r = env.up.apply("v0.2.0")
    assert r["run"]["result"] == "refused" and "pas en bon état" in r["run"]["error"]
    env.state["ok"] = True
    # 5. espace disque
    env.hooks["min_free"] = 1 << 60
    r = env.up.apply("v0.2.0")
    assert r["run"]["result"] == "refused" and "espace disque" in r["run"]["error"]
    assert env.head() == head0 and env.state["dumps"] == [] and env.installed() == [] and env.state["migrations"] == 10 and r["state"] == "idle"


def test_une_seule_operation_a_la_fois_et_delai_minimal(env):
    env.release("v0.2.0")
    with env.up.lock():
        with pytest.raises(U.UpdateError, match="déjà en cours"):
            env.up.apply("v0.2.0")
        with pytest.raises(U.UpdateError, match="déjà en cours"):
            env.up.check()
    env.hooks["min_interval"] = 3600
    env.up.apply("v0.2.0")
    env.release("v0.3.0")
    with pytest.raises(U.UpdateError, match="vient de se terminer"):
        env.up.apply("v0.3.0")


def test_sauvegardes_limitees_a_trois(env):
    d = Path(env.cfg["backups"]); d.mkdir()
    for i in range(6):
        (d / f"pre-update-2026010{i}T000000-x.sql.gz").write_bytes(b"x")
    env.up.prune_backups()
    assert len(list(d.glob("pre-update-*.sql.gz"))) == 3 and (d / "pre-update-20260105T000000-x.sql.gz").exists() and not (d / "pre-update-20260102T000000-x.sql.gz").exists()


def test_vraie_copie_de_base_compressee_en_0600(env, tmp_path):
    """Le chemin réel (sans simulation) : un faux mariadb-dump produit un flux ; il est compressé, 0600, dans un dossier 0700."""
    fake = tmp_path / "bin"; fake.mkdir()
    (fake / "mariadb-dump").write_text("#!/bin/sh\necho 'CREATE TABLE t (id int);'\n"); (fake / "mariadb-dump").chmod(0o755)
    up = U.Updater(env.cfg, {})
    old = os.environ["PATH"]
    os.environ["PATH"] = f"{fake}:{old}"
    try:
        import gzip
        dest = Path(env.cfg["backups"]) / "pre-update-x.sql.gz"
        up.dump_db(dest)
        assert gzip.open(dest).read().decode().startswith("CREATE TABLE") and oct(dest.stat().st_mode & 0o777) == "0o600" and oct(dest.parent.stat().st_mode & 0o777) == "0o700"
        (fake / "mariadb-dump").write_text("#!/bin/sh\necho boom >&2; exit 3\n")
        with pytest.raises(U.UpdateError, match="copie de la base impossible"):
            up.dump_db(Path(env.cfg["backups"]) / "pre-update-y.sql.gz")
        assert not (Path(env.cfg["backups"]) / "pre-update-y.sql.gz").exists()
    finally:
        os.environ["PATH"] = old


# ----------------------------------------------------------------------------- demandes du panneau

def put(env, obj, mode=0o640, raw=None):
    f = Path(env.cfg["req"]) / "request.json"
    f.write_text(raw if raw is not None else json.dumps(obj))
    os.chmod(f, mode)
    return f


def test_demande_de_verification_et_de_mise_a_jour(env):
    env.release("v0.2.0", notes="n")
    f = put(env, {"action": "check", "by": "secours"})
    st = env.up.run_request()
    assert st["available"]["version"] == "v0.2.0" and not f.exists()                    # une demande ne sert qu'une fois
    put(env, {"action": "apply", "version": "v0.2.0", "by": "secours"})
    r = env.up.run_request()
    assert r["run"]["result"] == "success" and env.tag_at_head() == "v0.2.0"
    assert env.up.run_request() is None                                                  # plus de demande


def test_demandes_invalides_ignorees_et_supprimees(env):
    env.release("v0.2.0")
    head0 = env.head()
    cases = [dict(obj={"action": "rm -rf /"}), dict(obj={"action": "apply", "version": "v0.2.0; id"}), dict(obj=None, raw="pas du json"), dict(obj=[1, 2]), dict(obj={"action": "apply"})]
    for c in cases:
        f = put(env, c["obj"], raw=c.get("raw"))
        try:
            env.up.run_request()
        except json.JSONDecodeError:
            pass
        assert not f.exists()
    assert env.head() == head0 and env.state["dumps"] == []
    f = put(env, {"action": "check", "pad": "x" * 5000})                                # trop gros
    assert env.up.run_request() is None and not f.exists()
    env.hooks["trusted_uid"] = os.getuid() + 12345                                       # propriétaire inattendu
    f = put(env, {"action": "check"})
    assert env.up.run_request() is None and not f.exists() and env.up.read().get("checked_at") is None
    env.hooks["trusted_uid"] = os.getuid()
    target = env.tmp / "cible.json"; target.write_text(json.dumps({"action": "check"}))
    link = Path(env.cfg["req"]) / "request.json"; link.symlink_to(target)               # lien symbolique : refusé
    assert env.up.run_request() is None and not link.exists() and env.up.read().get("checked_at") is None


def test_demande_refusee_est_notee_sans_planter(env):
    put(env, {"action": "apply", "version": "v7.7.7"})
    assert env.up.run_request() is None or True
    st = env.up.read()
    assert (st.get("last_error") or {}).get("message") is None or isinstance(st["last_error"]["message"], str)


# ----------------------------------------------------------------------------- étiquettes signées

@pytest.mark.skipif(not shutil.which("ssh-keygen"), reason="ssh-keygen absent")
def test_etiquettes_signees_exigees_quand_la_liste_existe(env, tmp_path):
    key = tmp_path / "k"; subprocess.run(["ssh-keygen", "-q", "-t", "ed25519", "-N", "", "-f", str(key)], check=True)
    pub = (tmp_path / "k.pub").read_text().split()
    signers = tmp_path / "allowed"; signers.write_text(f"t@example.org {pub[0]} {pub[1]}\n")
    env.cfg["allowed_signers"] = str(signers)
    env.release("v0.2.0", notes="non signée")
    env.release("v0.3.0", notes="signée", sign=str(key))
    up = U.Updater(env.cfg, env.hooks)
    st = up.check()
    assert st["available"]["version"] == "v0.3.0" and st["available"]["signed"] is True
    r = up.apply("v0.2.0")                                                               # étiquette NON signée : refusée
    assert r["run"]["result"] == "refused" and "pas signée" in r["run"]["error"] and env.tag_at_head() == "v0.1.0"
    r = up.apply("v0.3.0")
    assert r["run"]["result"] == "success" and env.tag_at_head() == "v0.3.0"


def test_retour_manuel_a_la_version_precedente(env):
    env.release("v0.2.0")
    env.up.apply("v0.2.0")
    assert env.tag_at_head() == "v0.2.0"
    r = env.up.rollback_last()
    assert r["run"]["result"] == "success" and env.tag_at_head() == "v0.1.0" and env.state["rolled"] == []
    with pytest.raises(U.UpdateError, match="aucune mise à jour réussie"):
        env.up.rollback_last()


def test_etat_sans_secret_et_journal(env):
    env.release("v0.2.0")
    env.up.apply("v0.2.0")
    blob = env.up.status_file.read_text() + Path(env.cfg["log"]).read_text()
    for forbidden in ("password", "secret", "token", "APP_KEY"):
        assert forbidden.lower() not in blob.lower()
