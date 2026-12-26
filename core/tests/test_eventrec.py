"""Enregistrement « sur événement » : copie du tampon glissant vers de vrais segments, uniquement autour des événements."""
import threading
import time
from datetime import datetime, timedelta, timezone

from nvr_core.eventrec import EventRecorder

T0 = datetime(2026, 12, 24, 10, 0, 0, tzinfo=timezone.utc)


class FakeRing:
    """Tampon factice : un fichier de 2 s toutes les 2 s à partir de T0 ; le dernier est « en cours » (exclu, comme le vrai)."""

    def __init__(self, tmp_path, n=40):
        self.dir = tmp_path / "ring"
        self.dir.mkdir()
        self.items = []
        for i in range(n):
            s = T0 + timedelta(seconds=2 * i)
            f = self.dir / f"{s.strftime('%Y%m%dT%H%M%SZ')}.mp4"
            f.write_bytes(b"x" * 100)
            self.items.append((s, s + timedelta(seconds=2), str(f)))
        self.closed = 15                              # il est 10:00:30 : les fichiers jusqu'à 10:00:28 sont fermés

    def files(self, cam, w0, w1):
        return [i for i in self.items[:self.closed] if i[0] < w1 and i[1] > w0]


def make(tmp_path, db, mode="event", can_write=True, vol=True):
    root = tmp_path / "vol"
    (root / "rec").mkdir(parents=True)
    if vol:
        (root / ".nvr-volume").write_text("x")
    ring = FakeRing(tmp_path)
    now = {"t": (T0 + timedelta(seconds=30)).timestamp()}
    rec = EventRecorder(db, str(root), False, ring, lambda c: mode, can_write=lambda: can_write, clock=lambda: now["t"])
    return root, ring, rec, now


def starts(db):
    return [str(r["start_at"])[11:19] for r in db.query("SELECT start_at FROM segments WHERE camera_id = 1 ORDER BY start_at")]


def test_copie_avant_pendant_apres_l_evenement(db, tmp_path):
    root, ring, rec, now = make(tmp_path, db)
    rec.step()
    assert starts(db) == []                                       # aucun événement : rien sur le disque
    at = (T0 + timedelta(seconds=20)).timestamp()
    rec.on_start(1, at, 6)                                        # avant : 6 s → à partir de 10:00:14
    rec.step()
    assert starts(db)[0] == "10:00:14" and starts(db)[-1] == "10:00:28"    # fichiers fermés jusqu'à présent (le dernier du tampon est exclu)
    rec.step()
    assert len(starts(db)) == 8                                   # idempotent : rien n'est copié ni inscrit deux fois
    rec.on_end(1, (T0 + timedelta(seconds=30)).timestamp(), 8)    # après : 8 s → jusqu'à 10:00:38 (dernier fichier : 10:00:36)
    now["t"] = (T0 + timedelta(seconds=60)).timestamp()
    ring.closed = 39                                              # le temps a passé : le tampon contient la suite
    rec.step()
    s = starts(db)
    assert s[0] == "10:00:14" and s[-1] == "10:00:36" and len(s) == 12, s
    assert 1 not in rec.state                                     # séquence terminée
    f = root / "rec/cam1/20261224T100014Z.mp4"
    assert f.read_bytes() == b"x" * 100 and not list((root / "rec/cam1").glob("*.part"))
    row = db.one("SELECT * FROM segments WHERE path = ?", ("rec/cam1/20261224T100014Z.mp4",))
    assert str(row["end_at"])[11:19] == "10:00:16" and row["size"] == 100 and not row["locked"]
    rec.step()
    assert len(starts(db)) == 12                                  # plus rien ensuite


def test_evenement_long_copie_au_fil_de_l_eau(db, tmp_path):
    root, ring, rec, now = make(tmp_path, db)
    ring.closed = 5
    rec.on_start(1, (T0 + timedelta(seconds=4)).timestamp(), 0)
    rec.step()
    n1 = len(starts(db))
    ring.closed = 20                                              # l'événement dure : le tampon a avancé, les anciens fichiers vont être purgés
    ring.items = ring.items[3:]                                   # … et les premiers ont disparu du tampon : déjà copiés, donc conservés
    rec.step()
    assert len(starts(db)) > n1 and "10:00:04" in starts(db)


def test_evenement_qui_reprend_pendant_l_apres_precedent(db, tmp_path):
    root, ring, rec, now = make(tmp_path, db)
    rec.on_start(1, (T0 + timedelta(seconds=10)).timestamp(), 4)
    rec.on_end(1, (T0 + timedelta(seconds=14)).timestamp(), 10)
    assert rec.state[1]["until"] is not None
    rec.on_start(1, (T0 + timedelta(seconds=20)).timestamp(), 4)   # reprise avant la fin du « après »
    assert rec.state[1]["until"] is None and rec.state[1]["from"] == T0 + timedelta(seconds=6)


def test_mode_non_evenement_rien_n_est_copie(db, tmp_path):
    for mode in ("off", "continuous"):
        sub = tmp_path / mode
        sub.mkdir()
        root, ring, rec, now = make(sub, db, mode=mode)
        rec.on_start(1, (T0 + timedelta(seconds=10)).timestamp(), 4)
        rec.step()
        assert starts(db) == [] and rec.state == {}, mode


def test_volume_absent_ou_disque_plein_rien_n_est_ecrit(db, tmp_path):
    root, ring, rec, now = make(tmp_path, db, vol=False)
    rec.on_start(1, (T0 + timedelta(seconds=10)).timestamp(), 4)
    rec.step()
    assert starts(db) == [] and not list((root / "rec").glob("cam*"))
    (root / ".nvr-volume").write_text("x")
    rec.can_write = lambda: False
    rec.step()
    assert starts(db) == []
    rec.can_write = lambda: True
    rec.step()
    assert starts(db)                                             # une fois le problème résolu, ce qui est encore dans le tampon est copié


def test_erreur_de_copie_signalee_sans_arreter(db, tmp_path, monkeypatch):
    root, ring, rec, now = make(tmp_path, db)
    import shutil
    monkeypatch.setattr(shutil, "copyfile", lambda *a, **k: (_ for _ in ()).throw(PermissionError(13, "Permission denied")))
    rec.on_start(1, (T0 + timedelta(seconds=10)).timestamp(), 4)
    rec.step()
    assert starts(db) == [] and rec.stats["errors"] > 0 and "Permission denied" in rec.last_error
