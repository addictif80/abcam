from nvr_core.storage import MARKER, VolumeNotReady, require_volume, volume_ready
import pytest


def test_refuse_sans_temoin(tmp_path):
    assert not volume_ready(tmp_path, require_mount=False)
    with pytest.raises(VolumeNotReady):
        require_volume(tmp_path, require_mount=False)


def test_accepte_avec_temoin(tmp_path):
    (tmp_path / MARKER).write_text("")
    assert volume_ready(tmp_path, require_mount=False)


def test_refuse_si_pas_un_montage(tmp_path):
    (tmp_path / MARKER).write_text("")
    assert not volume_ready(tmp_path, require_mount=True)  # tmp_path n'est pas un point de montage


def test_refuse_dossier_inexistant():
    assert not volume_ready("/mnt/nvr-inexistant", require_mount=False)
