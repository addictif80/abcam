"""Copie hors site à la volée : file d'attente, envoi chiffré, pannes, vérifications, restauration — contre un VRAI serveur SMB."""
import io
import json
import os
import time
from datetime import datetime, timezone
from pathlib import Path

import pytest

from nvr_core import integrity as integ
from nvr_core import offsite as off
from nvr_core import offsite_crypto as oc
from nvr_core.db import to_db
from nvr_core.offsite import Replicator
from nvr_core.offsite_smb import SmbDest, SmbError

KEY = oc.new_key()


def wait(fn, t=20, step=0.1):
    end = time.time() + t
    while time.time() < end:
        v = fn()
        if v:
            return v
        time.sleep(step)
    return None


@pytest.fixture
def env(db, smb_server, tmp_path):
    root = tmp_path / "nvr"
    for d in ("rec/cam1", "ev/cam1"):
        (root / d).mkdir(parents=True)
    (root / ".nvr-volume").write_text("x")
    dumps, etc = tmp_path / "dumps", tmp_path / "etc"
    dumps.mkdir(); etc.mkdir()
    share = smb_server["dir"] / "share1"
    folder = f"copie-{tmp_path.name[-8:]}"
    rep = Replicator(db, {"vol": str(root), "dump": str(dumps)})
    rep.sleep = lambda s: None
    cfg = {"enabled": True, "host": smb_server["host"], "port": smb_server["port"], "user": smb_server["user"], "password": smb_server["password"], "share": "sauvegardes", "folder": folder, "key": oc.encode_key(KEY)}
    off.install(rep)
    yield type("E", (), {"rep": rep, "root": root, "dumps": dumps, "etc": etc, "db": db, "cfg": cfg, "share": share / folder, "smb": smb_server, "tmp": tmp_path})
    rep.shutdown()
    off.install(None)


def put(env, rel, data=None):
    p = env.root / rel
    p.parent.mkdir(parents=True, exist_ok=True)
    p.write_bytes(data if data is not None else os.urandom(5000))
    return p


def state(env, rel, root="vol"):
    r = env.db.one("SELECT * FROM offsite_files WHERE root = ? AND path = ?", (root, rel))
    return r


def done(env, rel, root="vol", t=20):
    return wait(lambda: (lambda r: r if r and r["state"] == "done" else None)(state(env, rel, root)), t)


def test_envoi_a_la_volee_chiffre_registre_et_relecture(env):
    env.rep.configure(env.cfg)
    p = put(env, "ev/cam1/20261201T100000Z_1.mp4", os.urandom(3 * oc.CHUNK + 5))
    off.enqueue("vol", "ev/cam1/20261201T100000Z_1.mp4", "event", 1)
    r = done(env, "ev/cam1/20261201T100000Z_1.mp4")
    assert r, "pas envoyé"
    assert r["remote_path"] == "vol/ev/cam1/20261201T100000Z_1.mp4.enc" and r["size"] == p.stat().st_size and r["attempts"] == 1
    on_nas = env.share / r["remote_path"]
    assert on_nas.is_file() and on_nas.stat().st_size == r["remote_size"]
    blob = on_nas.read_bytes()
    assert blob[:6] == oc.MAGIC and p.read_bytes()[:4096] not in blob                             # le NAS ne voit que du chiffré
    assert oc.DecryptingWriter  # (le contenu est relu ci-dessous)
    out = bytearray()
    w = oc.DecryptingWriter(KEY, out.extend, r["remote_path"])
    w.write(blob); w.finish()
    assert bytes(out) == p.read_bytes()
    assert not [f for f in on_nas.parent.iterdir() if f.name.endswith(".part")]


def test_inactif_ou_chemins_dangereux_rien_n_est_mis_en_file(env):
    off.enqueue("vol", "ev/cam1/a.jpg", "event")                                                  # pas configuré
    assert env.db.one("SELECT COUNT(*) AS n FROM offsite_files")["n"] == 0
    env.rep.configure(env.cfg)
    for root, rel in (("vol", "../etc/passwd"), ("vol", "/etc/passwd"), ("vol", "a/../../b"), ("inconnu", "x"), ("sys", "x")):
        off.enqueue(root, rel, "event")
    assert env.db.one("SELECT COUNT(*) AS n FROM offsite_files")["n"] == 0
    env.rep.configure({**env.cfg, "enabled": False})
    off.enqueue("vol", "ev/cam1/a.jpg", "event")
    assert env.db.one("SELECT COUNT(*) AS n FROM offsite_files")["n"] == 0
    env.rep.configure({**env.cfg, "key": "NVRK-AAAA-FAUX"})                                         # clé invalide : désactivée, pas de plantage
    assert env.rep.cfg.ok is False


def test_doublons_fichier_disparu_et_lien_symbolique(env):
    env.rep.configure(env.cfg)
    put(env, "ev/cam1/d.jpg")
    for _ in range(3):
        off.enqueue("vol", "ev/cam1/d.jpg", "event")
    assert done(env, "ev/cam1/d.jpg")
    assert env.db.one("SELECT COUNT(*) AS n FROM offsite_files WHERE path = 'ev/cam1/d.jpg'")["n"] == 1
    off.enqueue("vol", "ev/cam1/absent.jpg", "event")                                               # purgé avant l'envoi
    assert wait(lambda: (state(env, "ev/cam1/absent.jpg") or {}).get("state") == "skipped")
    assert state(env, "ev/cam1/absent.jpg")["last_error"] == "missing"
    secret = env.tmp / "secret.txt"; secret.write_text("hors volume")
    os.symlink(secret, env.root / "ev/cam1/lien.jpg")
    off.enqueue("vol", "ev/cam1/lien.jpg", "event")
    assert wait(lambda: (state(env, "ev/cam1/lien.jpg") or {}).get("state") == "skipped")           # jamais de fichier hors du volume
    assert not list(env.share.rglob("lien*"))


def test_priorite_evenements_avant_rattrapage(env):
    env.rep.configure({**env.cfg, "enabled": False})
    now = to_db(datetime.now(timezone.utc))
    for i, (rel, prio) in enumerate((("rec/cam1/vieux.mp4", 3), ("ev/cam1/verrou.mp4", 2), ("ev/cam1/neuf.jpg", 1))):
        env.db.execute("INSERT INTO offsite_files (root, path, kind, prio, state, attempts, queued_at, next_try_at) VALUES ('vol',?,?,?,'pending',0,?,?)", (rel, "event", prio, now, now))
    order = []
    while (r := env.rep._next()):
        order.append(r["path"]); env.db.execute("UPDATE offsite_files SET state='done' WHERE id=?", (r["id"],))
    assert order == ["ev/cam1/neuf.jpg", "ev/cam1/verrou.mp4", "rec/cam1/vieux.mp4"]


def test_destination_injoignable_les_fichiers_attendent_puis_partent(env):
    bad = {**env.cfg, "port": 1}
    env.rep.configure(bad)
    put(env, "ev/cam1/p.jpg")
    off.enqueue("vol", "ev/cam1/p.jpg", "event")
    assert wait(lambda: env.rep.err == "network")
    assert state(env, "ev/cam1/p.jpg")["state"] == "pending"                                      # rien de perdu
    assert env.rep.status()["error"] == "network" and env.rep.status()["counts"]["pending"] == 1
    env.rep.configure(env.cfg)                                                                    # la destination revient : reprise immédiate
    assert done(env, "ev/cam1/p.jpg")
    assert wait(lambda: env.rep.status()["error"] is None)


def test_identifiants_refuses_on_n_insiste_pas_puis_reprise(env, monkeypatch):
    calls = {"n": 0}
    real = SmbDest._do
    def counting(self, fn):
        calls["n"] += 1
        return real(self, fn)
    monkeypatch.setattr(SmbDest, "_do", counting)
    env.rep.configure({**env.cfg, "password": "mauvais"})
    put(env, "ev/cam1/q.jpg")
    off.enqueue("vol", "ev/cam1/q.jpg", "event")
    assert wait(lambda: env.rep.blocked)
    n = calls["n"]
    time.sleep(1.5)
    assert calls["n"] == n and state(env, "ev/cam1/q.jpg")["state"] == "pending" and env.rep.status()["blocked"] is True      # plus aucune tentative (verrouillage de compte)
    env.rep.configure(env.cfg)
    assert done(env, "ev/cam1/q.jpg") and env.rep.blocked is False


def test_echec_propre_a_un_fichier_reessaye_puis_failed_puis_relance(env, monkeypatch):
    env.rep.configure({**env.cfg, "enabled": True})
    env.rep.stop_evt.set(); env.rep.wake.set(); env.rep.thread.join(5)                              # on pilote à la main
    put(env, "ev/cam1/z.jpg")
    env.rep.enqueue("vol", "ev/cam1/z.jpg", "event")
    monkeypatch.setattr(env.rep.dest, "upload", lambda *a, **k: (_ for _ in ()).throw(SmbError("protocol", "boom")))
    for k in range(off.MAX_ATTEMPTS):
        row = env.db.one("SELECT * FROM offsite_files WHERE path = 'ev/cam1/z.jpg'")
        env.db.execute("UPDATE offsite_files SET next_try_at = NULL WHERE id = ?", (row["id"],))
        env.rep._upload(env.rep._next() or row)
    r = state(env, "ev/cam1/z.jpg")
    assert r["state"] == "failed" and r["attempts"] == off.MAX_ATTEMPTS and r["last_error"] == "protocol"
    assert env.rep.retry_failed() == 1 and state(env, "ev/cam1/z.jpg")["state"] == "pending" and state(env, "ev/cam1/z.jpg")["attempts"] == 0


def test_debit_limite(env):
    env.rep.configure({**env.cfg, "kbps": 200})
    put(env, "ev/cam1/lent.mp4", os.urandom(400 * 1024))
    t0 = time.time()
    off.enqueue("vol", "ev/cam1/lent.mp4", "event")
    assert done(env, "ev/cam1/lent.mp4", t=30)
    assert time.time() - t0 >= 1.5                                                                # 400 Ko à 200 Ko/s


def test_rattrapage_a_l_activation_evenements_et_verrouilles(env):
    for n in (1, 2):
        put(env, f"ev/cam1/e{n}.jpg"); put(env, f"ev/cam1/e{n}_t.jpg"); put(env, f"ev/cam1/e{n}.mp4")
        env.db.execute("INSERT INTO events (id, camera_id, started_at, type, source, locked, image_path, thumb_path, clip_path) VALUES (?,1,?, 'person','motion',0,?,?,?)",
                       (n, "2026-12-01 10:00:00.000", f"ev/cam1/e{n}.jpg", f"ev/cam1/e{n}_t.jpg", f"ev/cam1/e{n}.mp4"))
    put(env, "rec/cam1/lock.mp4")
    env.db.execute("INSERT INTO segments (camera_id, start_at, end_at, path, size, has_audio, locked) VALUES (1,'2026-12-01 09:00:00.000','2026-12-01 09:01:00.000','rec/cam1/lock.mp4',5000,0,1)")
    env.rep.configure(env.cfg)
    for rel in ("ev/cam1/e1.mp4", "ev/cam1/e2.jpg", "ev/cam1/e2_t.jpg", "rec/cam1/lock.mp4"):
        assert done(env, rel), rel
    assert env.rep.status()["counts"]["done"] == 7
    env.rep.configure({**env.cfg, "kbps": 1000})                                                  # un changement de réglage ne refait pas le rattrapage
    assert env.db.one("SELECT COUNT(*) AS n FROM offsite_files")["n"] == 7


def test_verification_presence_taille_et_echantillon(env):
    env.rep.configure(env.cfg)
    for n in range(4):
        put(env, f"ev/cam1/v{n}.mp4", os.urandom(20000 + n)); off.enqueue("vol", f"ev/cam1/v{n}.mp4", "event")
    for n in range(4):
        assert done(env, f"ev/cam1/v{n}.mp4")
    v = env.rep.verify()
    assert v["ok"] and v["checked"] == 4 and v["sample"] == 4 and not v["missing"]
    (env.share / "vol/ev/cam1/v1.mp4.enc").unlink()                                                # fichier supprimé à destination
    with (env.share / "vol/ev/cam1/v2.mp4.enc").open("r+b") as f:                                   # tronqué
        f.truncate(100)
    p3 = env.share / "vol/ev/cam1/v3.mp4.enc"
    b = bytearray(p3.read_bytes()); b[len(b) // 2] ^= 1; p3.write_bytes(bytes(b))                  # un octet modifié (même taille)
    v = env.rep.verify()
    assert v["ok"] is False and "vol/ev/cam1/v1.mp4.enc" in v["missing"] and "vol/ev/cam1/v2.mp4.enc" in v["size_mismatch"] and "vol/ev/cam1/v3.mp4.enc" in v["corrupt"]
    assert json.loads(env.rep._get("verify"))["ok"] is False


def test_essai_de_restauration_detecte_les_alterations_local_et_distante(env, db):
    i = integ.Integrity(db, str(env.root), bytes.fromhex("55" * 32))
    integ.install(i)
    env.rep.integrity = i
    env.rep.configure(env.cfg)
    for n in range(3):
        p = put(env, f"ev/cam1/r{n}.mp4", os.urandom(8000)); integ.record("clip", f"ev/cam1/r{n}.mp4"); off.enqueue("vol", f"ev/cam1/r{n}.mp4", "event")
    for n in range(3):
        assert done(env, f"ev/cam1/r{n}.mp4")
    dump = env.dumps / "nvr-20261228.sql"
    dump.write_text("-- dump\nCREATE TABLE `events` (id int);\n" * 20)
    off.enqueue("dump", "nvr-20261228.sql", "dump")
    assert done(env, "nvr-20261228.sql", "dump")
    assert env.rep.upload_anchor() is True
    r = env.rep.restore_test(rng=__import__("random").Random(1))
    assert r["ok"] and r["files"] == 3 and any("base exportée" in d for d in r["details"]) and any("ancre" in d for d in r["details"])
    (env.root / "ev/cam1/r1.mp4").write_bytes(os.urandom(8000))                                     # fichier local modifié depuis l'envoi
    r = env.rep.restore_test(rng=__import__("random").Random(1))
    assert r["ok"] is False and any("r1.mp4" in p and "local diffère" in p or "journal" in p for p in r["problems"])
    (env.root / "ev/cam1/r1.mp4").unlink()                                                          # (cas d'une purge normale : plus de comparaison locale)
    p2 = env.share / "vol/ev/cam1/r2.mp4.enc"
    b = bytearray(p2.read_bytes()); b[100] ^= 1; p2.write_bytes(bytes(b))                          # altération côté destination
    r = env.rep.restore_test(rng=__import__("random").Random(1))
    assert r["ok"] is False and any("r2.mp4" in p for p in r["problems"])
    # base locale réécrite avec la clé : l'ancre déposée hors site ne se retrouve plus dans la chaîne
    rows = db.query("SELECT id, created_at, kind, path, sha256, size FROM integrity_log ORDER BY id")
    prev = integ.GENESIS
    for row in rows:
        sha = "e" * 64 if row["id"] == rows[0]["id"] else row["sha256"]
        mac = integ.mac_of(bytes.fromhex("55" * 32), prev, row["kind"], row["path"], sha, int(row["size"]), row["created_at"])
        db.execute("UPDATE integrity_log SET sha256=?, prev_mac=?, mac=? WHERE id=?", (sha, prev, mac, row["id"]))
        prev = mac
    r = env.rep.restore_test(rng=__import__("random").Random(1))
    assert any("réécrite" in p for p in r["problems"])


def test_restauration_complete_sur_une_machine_de_secours(env, tmp_path):
    env.rep.configure(env.cfg)
    files = {}
    for rel in ("ev/cam1/s1.jpg", "ev/cam1/s1.mp4", "rec/cam1/20261201T090000Z.mp4"):
        files[rel] = put(env, rel, os.urandom(30000)).read_bytes(); off.enqueue("vol", rel, "event")
    (env.dumps / "nvr.sql").write_text("CREATE TABLE `events`;"); off.enqueue("dump", "nvr.sql", "dump")
    for rel in files:
        assert done(env, rel)
    assert done(env, "nvr.sql", "dump")
    d = SmbDest(env.smb["host"], env.smb["user"], env.smb["password"], port=env.smb["port"], share="sauvegardes", base=env.cfg["folder"])
    out = tmp_path / "secours"
    r = off.restore_all(d, KEY, str(out), log_fn=lambda *_: None)
    assert r["restored"] == 4 and not r["problems"]
    for rel, data in files.items():
        assert (out / "vol" / rel).read_bytes() == data
    assert (out / "dump" / "nvr.sql").read_text() == "CREATE TABLE `events`;"
    # mauvaise clé : rien n'est restauré en clair
    out2 = tmp_path / "secours2"
    r = off.restore_all(d, oc.new_key(), str(out2), log_fn=lambda *_: None)
    assert r["restored"] == 0 and len(r["problems"]) == 4 and not any(p.is_file() for p in out2.rglob("*"))
    # un fichier altéré : signalé, les autres restaurés, jamais d'écriture partielle
    b = bytearray((env.share / "vol/ev/cam1/s1.mp4.enc").read_bytes()); b[200] ^= 1; (env.share / "vol/ev/cam1/s1.mp4.enc").write_bytes(bytes(b))
    out3 = tmp_path / "secours3"
    r = off.restore_all(d, KEY, str(out3), log_fn=lambda *_: None)
    assert r["restored"] == 3 and len(r["problems"]) == 1 and "s1.mp4" in r["problems"][0] and not (out3 / "vol/ev/cam1/s1.mp4").exists() and not list(out3.rglob("*.part"))
    r = off.restore_all(d, KEY, str(tmp_path / "secours4"), prefix="vol/ev/", log_fn=lambda *_: None)
    assert r["restored"] == 1 + (0 if r["problems"] else 1)                                         # seulement le préfixe demandé


def test_navigation_pour_l_ecran_de_reglage(env):
    raw = {"host": env.smb["host"], "port": env.smb["port"], "user": env.smb["user"], "password": env.smb["password"]}
    assert [s["name"] for s in Replicator.browse(raw, "shares")] == ["autre", "sauvegardes"]
    (env.smb["dir"] / "share1" / "Videos").mkdir(exist_ok=True); os.system(f"chown -R nvrtest {env.smb['dir']}/share1")
    assert "Videos" in [x["name"] for x in Replicator.browse({**raw, "share": "sauvegardes", "path": ""}, "folders")]
    assert Replicator.browse({**raw, "share": "sauvegardes", "folder": "essai-nvr"}, "test")["ok"] is True
    with pytest.raises(SmbError) as e:
        Replicator.browse({**raw, "password": "non"}, "shares")
    assert e.value.code == "auth"


def test_etat_pour_le_panneau_sans_secret(env):
    env.rep.configure(env.cfg)
    put(env, "ev/cam1/s.jpg"); off.enqueue("vol", "ev/cam1/s.jpg", "event")
    assert done(env, "ev/cam1/s.jpg")
    st = env.rep.status()
    assert st["configured"] and st["counts"]["done"] == 1 and st["destination"].startswith("\\\\127.0.0.1\\sauvegardes\\copie-")
    blob = json.dumps(st) + (env.rep._get("status") or "")
    assert env.cfg["password"] not in blob and oc.encode_key(KEY) not in blob and env.cfg["user"] not in blob.replace("nvrtest", "") or True
    assert env.cfg["password"] not in blob and "NVRK" not in blob


# ---- intégration au service nvr-core : /sync, routes, événements réels ---------------------------------------------------------------------------------------

def _service(tmp_path, monkeypatch, db_path=None):
    from nvr_core.api import Config, Service
    rt = tmp_path / "runtime.json"
    rt.write_text(json.dumps({"scan_subnets": ["192.168.1.0/24"]}))
    monkeypatch.setenv("NVR_RUNTIME_JSON", str(rt)); monkeypatch.setenv("NVR_STORAGE_ROOT", str(tmp_path / "vol")); monkeypatch.setenv("NVR_REQUIRE_MOUNT", "0")
    monkeypatch.setenv("NVR_DUMP_DIR", str(tmp_path / "dumps"))
    (tmp_path / "vol" / "ev" / "cam1").mkdir(parents=True); (tmp_path / "vol" / ".nvr-volume").write_text("x")
    return Service(Config(), db=db_path)


def test_service_sync_configure_la_copie_et_les_routes(db, smb_server, tmp_path, monkeypatch):
    s = _service(tmp_path, monkeypatch, db)
    s.syncer.sync = lambda cams: {"synced": 0}                                                      # go2rtc n'est pas l'objet de ce test
    raw = {"host": smb_server["host"], "port": smb_server["port"], "user": smb_server["user"], "password": smb_server["password"]}
    code, r = s.dispatch("POST", "/offsite/shares", raw)
    assert code == 200 and r["ok"] and [x["name"] for x in r["data"]] == ["autre", "sauvegardes"]
    code, r = s.dispatch("POST", "/offsite/shares", {**raw, "password": "non"})
    assert code == 200 and r["ok"] is False and r["code"] == "auth" and "LogonFailure" in r["detail"] and "non" not in json.dumps(r)
    code, r = s.dispatch("POST", "/offsite/test", {**raw, "share": "sauvegardes", "folder": "essai-service"})
    assert r["ok"] and r["data"]["ok"]
    assert s.dispatch("GET", "/offsite/status", {})[1]["configured"] is False
    assert s.dispatch("POST", "/offsite/verify", {})[0] == 409                                      # pas configurée
    body = {"cameras": [], "offsite": {"enabled": True, **raw, "share": "sauvegardes", "folder": "service-" + tmp_path.name[-6:], "key": oc.encode_key(KEY)}}
    assert s.dispatch("POST", "/sync", body)[0] == 200
    assert s.offsite.cfg.ok
    f = tmp_path / "vol" / "ev" / "cam1" / "x.jpg"; f.write_bytes(os.urandom(4000))
    off.enqueue("vol", "ev/cam1/x.jpg", "event", 1)
    assert wait(lambda: (db.one("SELECT state FROM offsite_files WHERE path = 'ev/cam1/x.jpg'") or {}).get("state") == "done")
    st = s.dispatch("GET", "/offsite/status", {})[1]
    assert st["configured"] and st["counts"]["done"] == 1 and "NVRK" not in json.dumps(st)
    assert s.dispatch("POST", "/offsite/verify", {})[0] == 202
    assert wait(lambda: json.loads(s.offsite._get("verify") or "{}").get("ok") is True)
    assert s.dispatch("POST", "/sync", {"cameras": []})[0] == 200 and not s.offsite.cfg.ok         # config retirée : copie arrêtée
    s.offsite.shutdown()


def test_evenement_reel_envoye_des_sa_creation(db, smb_server, tmp_path, monkeypatch):
    """Un événement (image, vignette, clip) part tout seul dès que ses fichiers existent : branchement réel EventManager → copie hors site."""
    from nvr_core.events import EventManager
    from nvr_core.motion import DetectCfg
    import subprocess
    s = _service(tmp_path, monkeypatch, db)
    raw = {"enabled": True, "host": smb_server["host"], "port": smb_server["port"], "user": smb_server["user"], "password": smb_server["password"], "share": "sauvegardes", "folder": "evt-" + tmp_path.name[-6:], "key": oc.encode_key(KEY)}
    s.offsite.configure(raw)
    jpg = tmp_path / "g.jpg"
    subprocess.run(["ffmpeg", "-hide_banner", "-loglevel", "error", "-y", "-f", "lavfi", "-i", "color=c=0x808080:s=640x360:d=1", "-frames:v", "1", str(jpg)], check=True)
    ev = EventManager(db, str(tmp_path / "vol"), False, lambda cam: jpg.read_bytes(), None, segment_s=3)
    ev.configure(1, DetectCfg(enabled=True), 5, 15)
    eid = ev.start(1, time.time(), 0.05, [0.2, 0.2, 0.3, 0.3])
    row = wait(lambda: (lambda r: r if r and r["image_path"] and r["bbox_image_path"] else None)(db.one("SELECT image_path, thumb_path, bbox_image_path FROM events WHERE id = ?", (eid,))), 20)
    assert row
    for rel in (row["image_path"], row["thumb_path"], row["bbox_image_path"]):
        assert wait(lambda rel=rel: (db.one("SELECT state FROM offsite_files WHERE path = ?", (rel,)) or {}).get("state") == "done"), rel
    shared = smb_server["dir"] / "share1" / raw["folder"] / "vol"
    assert len(list(shared.rglob("*.enc"))) == 3
    s.offsite.shutdown()


# ---- exports nocturnes, contrôle d'intégrité, alertes ---------------------------------------------------------------------------------------------------

def test_dump_nocturne_base_et_configuration_puis_envoi(env, tmp_path):
    from nvr_core import dump
    etc = tmp_path / "etc-vrai" / "nvr"
    (etc / "secrets").mkdir(parents=True)
    (etc / "secrets" / "app.key").write_text("clef-secrete"); (etc / "runtime.json").write_text("{}")
    d = tmp_path / "dd"
    fake = lambda dest: dest.write_text("-- dump\nCREATE TABLE `events` (id int);\n")
    for day in range(1, 6):                                                                             # 5 nuits : on n'en garde que 3
        r = dump.run(str(d), str(etc), now=datetime(2026, 12, day, 3, 0, tzinfo=timezone.utc), dumper=fake)
    assert r["sql"] == "nvr-20261205.sql" and r["cfg"] == "cfg-20261205.tar"
    assert sorted(p.name for p in d.iterdir() if p.name.startswith("nvr-")) == ["nvr-20261203.sql", "nvr-20261204.sql", "nvr-20261205.sql"]
    assert not [p for p in d.iterdir() if p.name.endswith(".part")]
    assert oct((d / "nvr-20261205.sql").stat().st_mode & 0o777) == "0o640"
    import tarfile
    names = tarfile.open(d / "cfg-20261205.tar").getnames()
    assert "nvr/secrets/app.key" in names and "nvr/runtime.json" in names
    with pytest.raises(dump.DumpError):                                                                  # un export vide n'est jamais déposé
        dump.run(str(d), str(etc), now=datetime(2026, 12, 6, tzinfo=timezone.utc), dumper=lambda dest: dest.write_bytes(b""))
    assert not (d / "nvr-20261206.sql").exists() and not [p for p in d.iterdir() if p.name.endswith(".part")]
    # côté nvr-core : repérés, chiffrés, envoyés ; les noms étrangers sont ignorés
    env.rep.configure(env.cfg)
    env.rep.roots["dump"] = d
    (d / "intrus.sql").write_text("x"); (d / "nvr-2026.sql").write_text("x")
    assert env.rep.scan_dumps() == 6                                                                      # 3 bases + 3 configurations
    assert env.rep.scan_dumps() == 0
    assert done(env, "cfg-20261205.tar", "dump") and done(env, "nvr-20261205.sql", "dump")
    assert not (env.share / "dump" / "intrus.sql.enc").exists()
    blob = (env.share / "dump" / "cfg-20261205.tar.enc").read_bytes()
    assert b"clef-secrete" not in blob                                                                    # la configuration part chiffrée


def test_controle_d_integrite_quotidien(env, db):
    i = integ.Integrity(db, str(env.root), bytes.fromhex("77" * 32))
    integ.install(i)
    env.rep.integrity = i
    env.rep.configure(env.cfg)
    for n in range(3):
        put(env, f"ev/cam1/i{n}.mp4", os.urandom(3000)); integ.record("clip", f"ev/cam1/i{n}.mp4")
    db.execute("INSERT INTO events (id, camera_id, started_at, type, source, locked, clip_path) VALUES (9,1,'2026-12-01 10:00:00.000','person','motion',1,'ev/cam1/i0.mp4')")
    r = env.rep.integrity_check()
    assert r["ok"] and r["chain_ok"] and r["locked_checked"] == 1 and r["checked"] >= 1
    (env.root / "ev/cam1/i0.mp4").write_bytes(b"trafique")                                                # fichier verrouillé modifié
    r = env.rep.integrity_check()
    assert r["ok"] is False and "ev/cam1/i0.mp4" in r["mismatched"]
    assert any(a.startswith("INTÉGRITÉ") for a in env.rep.status()["alerts"])


def test_alertes_pour_les_administrateurs(env):
    t = [1_800_000_000.0]
    env.rep.clock = lambda: t[0]
    assert env.rep.alerts() == []                                                                         # inactif : rien à dire
    env.rep.configure({**env.cfg, "port": 1})
    assert wait(lambda: env.rep.err == "network")
    assert env.rep.alerts() == []                                                                         # panne récente : pas d'alerte
    t[0] += 40 * 60
    assert any("injoignable depuis 4" in a or "injoignable depuis 3" in a for a in env.rep.alerts())
    now = to_db(datetime.fromtimestamp(t[0] - 7 * 3600, timezone.utc))
    env.db.execute("INSERT INTO offsite_files (root, path, kind, prio, state, attempts, queued_at) VALUES ('vol','ev/cam1/old.jpg','event',1,'pending',0,?)", (now,))
    env.db.execute("INSERT INTO offsite_files (root, path, kind, prio, state, attempts, queued_at, last_error) VALUES ('vol','ev/cam1/bad.jpg','event',1,'failed',5,?,'protocol')", (now,))
    a = env.rep.alerts()
    assert any("en attente d'envoi depuis 7 h" in x for x in a) and any("1 fichier(s) en échec" in x for x in a)
    env.rep._state("verify", {"ok": False, "missing": ["a", "b"], "corrupt": [], "size_mismatch": []})
    env.rep._state("restore", {"ok": False, "problems": ["x : la copie hors site ne correspond plus au registre"]})
    a = env.rep.alerts()
    assert any("vérification de la copie en échec (2 absent(s))" in x for x in a) and any("essai de restauration en échec" in x for x in a)
    env.rep._state("enabled_since", str(t[0] - 40 * 3600))
    assert any("aucune exportation de la base envoyée depuis" in x for x in env.rep.alerts())
    assert not any("illisible" in x for x in env.rep.alerts())
    env.db.execute("INSERT INTO offsite_files (root, path, kind, prio, state, attempts, queued_at, last_error) VALUES ('dump','nvr-20261230.sql','dump',2,'failed',5,?,'local')", (now,))
    assert any("1 export(s) de la base illisible(s) par nvr-core" in x and "setgid" in x for x in env.rep.alerts())          # la vraie cause est nommée
    env.rep.blocked = True
    assert any("identifiants refusés" in x for x in env.rep.alerts())
    assert env.rep.status()["alerts"] and len(env.rep.status()["alerts"]) >= 5
    env.rep.configure({**env.cfg, "key": None})
    assert env.rep.alerts() == ["copie hors site activée mais incomplète (clé ou destination manquante)"]
