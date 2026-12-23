"""Garde-fou du volume vidéo : aucune écriture ni purge si /mnt/nvr n'est pas le disque attendu."""
import os
from pathlib import Path

MARKER = ".nvr-volume"


class VolumeNotReady(RuntimeError):
    pass


def volume_ready(root: str | os.PathLike, require_mount: bool = True) -> bool:
    """Vrai seulement si `root` est un point de montage ET porte le fichier-témoin.

    Le témoin est créé par l'installateur sur le disque monté ; s'il manque (disque non monté, donc
    écriture sur `/`), on refuse. `require_mount=False` est réservé aux tests."""
    p = Path(root)
    if require_mount and not os.path.ismount(p):
        return False
    return (p / MARKER).is_file()


def require_volume(root: str | os.PathLike, require_mount: bool = True) -> Path:
    if not volume_ready(root, require_mount):
        raise VolumeNotReady(f"{root} n'est pas un volume NVR monté et initialisé")
    return Path(root)
