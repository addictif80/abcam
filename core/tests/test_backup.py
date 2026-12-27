"""Sauvegarde hors site (restic RÉEL sur un dépôt local), intégrité, essai de restauration, erreurs sans fuite de secrets."""
import json
import os
import random
import shutil
import subprocess
from datetime import datetime, timedelta, timezone
from pathlib import Path

import pytest

from nvr_core import backup as bk
from nvr_core import integrity as integ
from nvr_core.backup import BackupError, Config, Runner

pytestmark = pytest.mark.skipif(not shutil.which("restic"), reason="restic indisponible")
KEY = bytes.fromhex("33" * 32)
PASSWORD = "mot-de-passe-restic-TRES-secret-42"


def fake_dump(dest: Path) -> None:
    dest.write_text("-- MariaDB dump\n" + "CREATE TABLE `events` (id int);\nCREATE TABLE `integrity_log` (id int);\nINSERT INTO `events` VALUES (1);\n" * 3 + "-- Dump completed on 2026-12-31\n" + "-- " + "x" * 200 + "\n")


@pytest.fixture
def env(db, tmp_path):
    root = tmp_path / "nvr"
    for d in ("rec/cam1", "ev/cam1"):
        (root / d).mkdir(parents=True)
    (root / ".nvr-volume").write_text("x")
    etc = tmp_path / "etc"
    (etc / "keys").mkdir(parents=True)
    (etc / "runtime.json").write_text('{"domain":"x"}')
    (etc / "keys" / "app.key").write_text("cle-chiffrement")
    (etc / "backup.env").write_text(f"RESTIC_PASSWORD={PASSWORD}\n")                      # NE DOIT PAS partir dans la sauvegarde
    (etc / "integrity.key").write_text(KEY.hex())
    repo = tmp_path / "repo"
    e = {"RESTIC_REPOSITORY": str(repo), "RESTIC_PASSWORD": PASSWORD}
    cfg = Config(e, str(tmp_path / "state"), str(tmp_path / "work"), str(root), str(etc))
    i = integ.Integrity(db, str(root), KEY)
    integ.install(i)
    r = Runner(cfg, db, KEY, dump=fake_dump)
    r.init_repo()
    yield type("E", (), {"root": root, "etc": etc, "cfg": cfg, "runner": r, "db": db, "repo": repo, "tmp": tmp_path, "integ": i})
    integ.install(None)


def put(env, rel, data):
    p = env.root / rel
    p.parent.mkdir(parents=True, exist_ok=True)
    p.write_bytes(data)
    integ.record("segment" if rel.startswith("rec/") else ("clip" if rel.endswith(".mp4") else "image"), rel)
    return p


def lock_event(env, n, clip=True):
    img, thumb = f"ev/cam1/20261201T10000{n}Z_{n}.jpg", f"ev/cam1/20261201T10000{n}Z_{n}_t.jpg"
    put(env, img, os.urandom(3000)); put(env, thumb, os.urandom(500))
    clipp = None
    if clip:
        clipp = f"ev/cam1/20261201T10000{n}Z_{n}.mp4"
        put(env, clipp, os.urandom(20000))
    env.db.execute("INSERT INTO events (id, camera_id, started_at, type, source, locked, image_path, thumb_path, clip_path) VALUES (?,?,?,?,?,1,?,?,?)",
                   (n, 1, "2026-12-01 10:00:00.000", "person", "motion", img, thumb, clipp))
    return [img, thumb] + ([clipp] if clipp else [])


def lock_segment(env, n):
    rel = f"rec/cam1/20261201T0{n}0000Z.mp4"
    put(env, rel, os.urandom(30000))
    env.db.execute("INSERT INTO segments (camera_id, start_at, end_at, path, size, has_audio, locked) VALUES (1, ?, ?, ?, 30000, 0, 1)", (f"2026-12-01 0{n}:00:00.000", f"2026-12-01 0{n}:01:00.000", rel))
    return rel


def snapshot_files(env):
    out = subprocess.run(["restic", "ls", "latest", "--json"], capture_output=True, text=True, env={**os.environ, **env.cfg.env, "RESTIC_CACHE_DIR": str(env.tmp / "c")})
    return {json.loads(l)["path"] for l in out.stdout.splitlines() if l.startswith("{") and '"type":"file"' in l.replace(" ", "")}


def test_sauvegarde_complete_contenu_exact_et_rien_en_clair(env):
    kept = lock_event(env, 1) + lock_event(env, 2, clip=False) + [lock_segment(env, 1)]
    put(env, "rec/cam1/20261201T050000Z.mp4", os.urandom(1000))                              # segment NON verrouillé : hors sauvegarde
    env.db.execute("INSERT INTO segments (camera_id, start_at, end_at, path, size, has_audio, locked) VALUES (1,'2026-12-01 05:00:00.000','2026-12-01 05:01:00.000','rec/cam1/20261201T050000Z.mp4',1000,0,0)")
    res = env.runner.backup()
    assert res["ok"] and res["locked_files"] == len(kept) and res["locked_missing"] == 0 and res["files"] >= len(kept) + 4
    names = snapshot_files(env)
    for rel in kept:
        assert str(env.root / rel) in names
    assert str(env.root / "rec/cam1/20261201T050000Z.mp4") not in names                       # le non verrouillé n'est pas sauvegardé
    base = {Path(n).name for n in names}
    assert {"nvr.sql", "integrity-anchor.json", "runtime.json", "app.key", "integrity.key"} <= base and "backup.env" not in base     # config et clés : oui ; le mot de passe de la sauvegarde : jamais
    assert not (env.cfg.work / "stage").exists()                                              # la base exportée n'est pas laissée sur le disque
    st = env.runner.status()
    assert st["backup"]["ok"] is True and st["backup"]["last_ok_at"] and st["anchor"]["chain_ok"] is True and st["configured"] is True
    assert PASSWORD not in json.dumps(st) and st["repo"]["kind"] == "local"
    # le dépôt est chiffré : ni le contenu d'un fichier ni la base ne se lisent dans le dépôt
    blob = b"".join(p.read_bytes() for p in env.repo.rglob("*") if p.is_file())
    assert b"CREATE TABLE" not in blob and b"cle-chiffrement" not in blob


def test_les_elements_verrouilles_manquants_sont_comptes(env):
    kept = lock_event(env, 1)
    (env.root / kept[2]).unlink()                                                             # clip disparu
    res = env.runner.backup()
    assert res["locked_missing"] == 1 and res["locked_files"] == 2


def test_rotation_des_instantanes(env, monkeypatch):
    monkeypatch.setattr(bk, "KEEP", {"daily": 1, "weekly": 0, "monthly": 0})
    lock_event(env, 1)
    for _ in range(3):
        env.runner.backup()
    snaps = json.loads(env.runner._run(["snapshots", "--json", "--tag", "nvr"]).stdout)
    assert len(snaps) == 1                                                                   # un seul instantané par jour conservé


def test_essai_de_restauration_ok_puis_detecte_un_fichier_local_modifie(env):
    files = lock_event(env, 1) + [lock_segment(env, 1)]
    env.runner.backup()
    r = env.runner.restore_test(rng=random.Random(1))
    assert r["ok"] and r["files"] == len(files) and not r["problems"] and any("ancre" in d for d in r["details"])
    assert env.runner.status()["restore_test"]["ok"] is True
    # quelqu'un modifie une vidéo verrouillée SUR LE DISQUE : la copie hors site (intacte) le révèle
    (env.root / files[2]).write_bytes(os.urandom(20000))
    with pytest.raises(BackupError) as e:
        env.runner.restore_test(rng=random.Random(1))
    assert e.value.code == "integrity" and files[2] in e.value.detail
    st = env.runner.status()["restore_test"]
    assert st["ok"] is False and st["problems"]


def test_ancre_hors_site_detecte_la_base_reecrite_meme_avec_la_cle(env):
    lock_event(env, 1)
    env.runner.backup()
    rows = env.db.query("SELECT id, created_at, kind, path, sha256, size FROM integrity_log ORDER BY id")
    prev = integ.GENESIS
    for r in rows:                                                                           # chaîne entièrement recalculée (l'attaquant a la clé)
        sha = "e" * 64 if r["id"] == rows[0]["id"] else r["sha256"]
        mac = integ.mac_of(KEY, prev, r["kind"], r["path"], sha, int(r["size"]), r["created_at"])
        env.db.execute("UPDATE integrity_log SET sha256=?, prev_mac=?, mac=? WHERE id=?", (sha, prev, mac, r["id"]))
        prev = mac
    assert env.integ.verify_chain()["ok"] is True
    with pytest.raises(BackupError) as e:
        env.runner.restore_test(rng=random.Random(1))
    assert "réécrite" in e.value.detail
    v = env.runner.verify()
    assert v["ok"] is False and v["anchor_ok"] is False


def test_signature_de_l_ancre(env):
    a = env.runner.anchor()
    assert bk.Runner.anchor_valid(a, KEY) and not bk.Runner.anchor_valid({**a, "id": a["id"] + 1}, KEY) and not bk.Runner.anchor_valid(a, bytes.fromhex("44" * 32))


def test_verification_locale_fichier_modifie_chaine_rompue_fichier_disparu(env):
    files = lock_event(env, 1) + [lock_segment(env, 1)]
    for n in range(10):
        put(env, f"rec/cam1/free{n}.mp4", os.urandom(200))
    env.runner.backup()
    v = env.runner.verify(sample=1.0)
    assert v["ok"] and v["chain_ok"] and v["anchor_ok"] and v["locked_checked"] == len(files)
    (env.root / files[0]).write_bytes(b"altere")
    (env.root / "rec/cam1/free3.mp4").unlink()
    v = env.runner.verify(sample=1.0)
    assert v["ok"] is False and files[0] in v["mismatched"] and "rec/cam1/free3.mp4" in v["missing"]
    assert any("INTÉGRITÉ" in a for a in bk.alerts(env.runner.status()))


def test_controle_du_depot_et_corruption_detectee(env):
    lock_event(env, 1)
    env.runner.backup()
    assert env.runner.check()["ok"] is True
    for p in env.repo.glob("data/*/*"):                                                      # un bloc de données du dépôt est altéré
        b = bytearray(p.read_bytes()); b[len(b) // 2] ^= 0xFF; p.write_bytes(bytes(b))
    with pytest.raises(BackupError) as e:
        env.runner.check()
    assert e.value.code == "restic" and env.runner.status()["check"]["ok"] is False


def test_erreurs_courtes_sans_fuite_de_secret(env, tmp_path):
    lock_event(env, 1)
    bad = Config({**env.cfg.env, "RESTIC_PASSWORD": "mauvais-mot-de-passe-123"}, str(env.cfg.state), str(env.cfg.work), str(env.root), str(env.etc))
    with pytest.raises(BackupError) as e:
        Runner(bad, env.db, KEY, dump=fake_dump).backup()
    assert e.value.code == "auth" and "mauvais-mot-de-passe-123" not in e.value.detail
    gone = Config({**env.cfg.env, "RESTIC_REPOSITORY": str(tmp_path / "inexistant")}, str(env.cfg.state), str(env.cfg.work), str(env.root), str(env.etc))
    with pytest.raises(BackupError) as e:
        Runner(gone, env.db, KEY, dump=fake_dump).backup()
    assert e.value.code == "repo"
    def broken(dest):
        raise BackupError("dump", f"erreur avec {PASSWORD}")
    with pytest.raises(BackupError) as e:
        Runner(env.cfg, env.db, KEY, dump=broken).backup()
    assert e.value.code == "dump"
    st = env.runner.status()
    assert st["backup"]["ok"] is False and st["backup"]["error"] == "dump"
    assert not (env.cfg.work / "stage").exists()


def test_deux_operations_simultanees_refusees(env):
    import fcntl
    env.cfg.work.mkdir(parents=True, exist_ok=True)
    f = open(env.cfg.work / "run.lock", "w")
    fcntl.flock(f, fcntl.LOCK_EX | fcntl.LOCK_NB)
    with pytest.raises(BackupError) as e:
        env.runner.backup()
    assert e.value.code == "busy"
    f.close()


def test_base_vide_refusee(env):
    with pytest.raises(BackupError) as e:
        Runner(env.cfg, env.db, KEY, dump=lambda d: d.write_text("x")).backup()
    assert e.value.code == "dump"


def test_alertes():
    now = datetime(2026, 12, 31, 12, 0, tzinfo=timezone.utc)
    ok = {"configured": True, "backup": {"ok": True, "last_ok_at": "2026-12-31T03:20:00Z"}, "check": {"ok": True}, "restore_test": {"ok": True}, "integrity": {"ok": True}}
    assert bk.alerts(ok, now) == [] and bk.alerts({}, now) == []
    old = {**ok, "backup": {"ok": True, "last_ok_at": "2026-12-29T03:20:00Z"}}
    assert any("depuis 56 h" in a for a in bk.alerts(old, now))
    assert any("toujours" in a for a in bk.alerts({"configured": True, "backup": {}}, now))
    bad = {**ok, "backup": {"ok": False, "error": "repo", "last_ok_at": "2026-12-31T03:20:00Z"}, "check": {"ok": False, "error": "restic"}, "restore_test": {"ok": False, "error": "integrity"}}
    assert len(bk.alerts(bad, now)) == 3
    assert any("chaîne rompue" in a for a in bk.alerts({**ok, "integrity": {"ok": False, "chain_ok": False}}, now))
    assert any("ancre" in a for a in bk.alerts({**ok, "integrity": {"ok": False, "chain_ok": True, "anchor_ok": False}}, now))


def test_config_et_masquage():
    e = bk.parse_env("# c\nRESTIC_REPOSITORY='sftp:u@nas:/b'\nRESTIC_PASSWORD=\"p w\"\n\nvide\n")
    assert e == {"RESTIC_REPOSITORY": "sftp:u@nas:/b", "RESTIC_PASSWORD": "p w"}
    assert bk.repo_kind("sftp:u@h:/x") == "sftp" and bk.repo_kind("s3:https://h/b") == "s3" and bk.repo_kind("rest:https://u:p@h/") == "rest" and bk.repo_kind("/mnt/x") == "local"
    assert bk.mask_repo("rest:https://user:secret@h:8000/repo") == "rest:https://user:***@h:8000/repo"
    with pytest.raises(BackupError):
        Config({"RESTIC_REPOSITORY": "/x"}, "/s", "/w", "/r")
    with pytest.raises(BackupError):
        Config.load("/nonexistant/backup.env", state_dir="/s", work_dir="/w", root="/r")


def test_ligne_de_commande_run_verify_status_requetes(env, monkeypatch, capsys):
    lock_event(env, 1)
    (env.etc / "backup.env").write_text(f"RESTIC_REPOSITORY={env.repo}\nRESTIC_PASSWORD={PASSWORD}\n")
    dsn = env.db.dsn
    monkeypatch.setenv("NVR_DB", dsn)
    monkeypatch.setenv("NVR_STORAGE_ROOT", str(env.root))
    monkeypatch.setenv("NVR_BACKUP_ENV", str(env.etc / "backup.env")); monkeypatch.setenv("NVR_BACKUP_STATE", str(env.cfg.state)); monkeypatch.setenv("NVR_BACKUP_WORK", str(env.cfg.work))
    monkeypatch.setenv("NVR_BACKUP_ETC", str(env.etc)); monkeypatch.setenv("NVR_BACKUP_IKEY", str(env.etc / "integrity.key")); monkeypatch.setenv("NVR_BACKUP_REQ", str(env.tmp / "req"))
    monkeypatch.setattr(bk.Runner, "_mariadb_dump", lambda self, dest: fake_dump(dest))
    monkeypatch.setattr(bk.Runner, "__init__", (lambda orig: lambda self, cfg, db, key, dump=None, restic=None, now=None: orig(self, cfg, db, key, dump=fake_dump, restic=restic, now=now))(bk.Runner.__init__))
    assert bk.main([]) == 2 and bk.main(["inconnue"]) == 2
    assert bk.main(["run"]) == 0
    out = capsys.readouterr().out
    assert "sauvegarde" in out and "intégrité locale" in out and PASSWORD not in out
    assert bk.main(["verify"]) == 0
    assert bk.main(["status"]) == 0 and "last_ok_at" in capsys.readouterr().out
    req = env.tmp / "req"; req.mkdir()
    (req / "verify").write_text(""); (req / "n'importe quoi").write_text("")                 # seules les actions connues sont exécutées
    assert bk.main(["requests"]) == 0 and not (req / "verify").exists() and (req / "n'importe quoi").exists()
    (env.etc / "backup.env").write_text("RESTIC_REPOSITORY=/x\n")                              # mot de passe absent
    assert bk.main(["run"]) == 1 and "config" in capsys.readouterr().err
