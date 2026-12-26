#!/usr/bin/env python3
"""Icônes de l'application (dessin original : caméra de surveillance stylisée). Usage : tools/make_icons.py app/public/icons"""
import sys
from pathlib import Path

from PIL import Image, ImageDraw

BG, FG, ACC = (14, 18, 23), (232, 237, 242), (47, 125, 209)


def glyph(d: ImageDraw.ImageDraw, size: int, scale: float, fg=FG, acc=ACC, lens=True):
    """Corps de caméra + objectif + support, centré dans un carré de côté `size`, occupant `scale` de la largeur."""
    u = size * scale / 100.0                     # unité : 1 % de la largeur occupée
    ox, oy = size * (1 - scale) / 2, size * (1 - scale) / 2

    def p(x, y):
        return (ox + x * u, oy + y * u)
    d.rounded_rectangle([p(8, 28), p(72, 66)], radius=9 * u, fill=fg)                        # corps
    d.polygon([p(72, 40), p(94, 28), p(94, 66), p(72, 54)], fill=fg)                           # capot / objectif en biais
    if lens:
        d.ellipse([p(24, 36), p(52, 60)], fill=acc)
        d.ellipse([p(33, 43), p(43, 53)], fill=BG)
    d.rectangle([p(36, 66), p(44, 78)], fill=fg)                                               # col
    d.rounded_rectangle([p(24, 78), p(56, 86)], radius=3 * u, fill=fg)                         # pied


def main(out: Path):
    out.mkdir(parents=True, exist_ok=True)
    for size, name, scale, rounded in ((192, "icon-192.png", .62, True), (512, "icon-512.png", .62, True), (512, "icon-maskable-512.png", .50, False), (180, "apple-touch-icon.png", .62, False)):
        im = Image.new("RGB" if not rounded else "RGBA", (size, size), BG if not rounded else (0, 0, 0, 0))
        d = ImageDraw.Draw(im)
        if rounded:
            d.rounded_rectangle([0, 0, size - 1, size - 1], radius=size * 0.2, fill=BG)
        glyph(d, size, scale)
        im.save(out / name, optimize=True)
    # Pastille monochrome (barre d'état Android) : blanc sur transparent
    b = Image.new("RGBA", (96, 96), (0, 0, 0, 0))
    glyph(ImageDraw.Draw(b), 96, .86, fg=(255, 255, 255, 255), acc=(255, 255, 255, 255), lens=False)
    b.save(out / "badge-96.png", optimize=True)


if __name__ == "__main__":
    main(Path(sys.argv[1] if len(sys.argv) > 1 else "app/public/icons"))
