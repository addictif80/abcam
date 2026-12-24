#!/usr/bin/env python3
"""Génère deux courtes vidéos H.264 (principal 1280×720, secondaire 640×360) pour les essais de détection de mouvement :
20 s en boucle = 10 s de scène FIXE puis un carré blanc qui traverse l'image (visible en niveaux de gris). Usage de test uniquement."""
import subprocess
import sys

out_main, out_sub = sys.argv[1], sys.argv[2]
for out, w, h in ((out_main, 1280, 720), (out_sub, 640, 360)):
    sc = w / 1280
    box, x0, speed = int(160 * sc), int(100 * sc), int(160 * sc)
    # NB : dans « drawbox », t = épaisseur ; dans « overlay », t = temps. D'où overlay.
    fc = f"[0][1]overlay=x='if(gte(mod(t,20),10),{x0}+mod(t,10)*{speed},{x0})':y={h // 2 - box // 2}:shortest=1,format=yuv420p"
    subprocess.run(["ffmpeg", "-hide_banner", "-loglevel", "error", "-y", "-f", "lavfi", "-i", f"color=c=0x505050:s={w}x{h}:r=15:d=20",
                    "-f", "lavfi", "-i", f"color=c=white:s={box}x{box}:r=15:d=20", "-filter_complex", fc,
                    "-c:v", "libx264", "-preset", "veryfast", "-g", "15", "-profile:v", "baseline", out], check=True)
