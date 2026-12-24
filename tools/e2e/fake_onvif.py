#!/usr/bin/env python3
"""Fausse caméra ONVIF PTZ pour l'essai de bout en bout : écoute sur host:port et écrit son état dans un fichier JSON."""
import json
import os
import sys
import time

sys.path.insert(0, os.path.join(os.path.dirname(__file__), "..", "..", "core"))
from tests.fakes import FakePtzCamera  # noqa: E402

host, port, out = sys.argv[1], int(sys.argv[2]), sys.argv[3]
cam = FakePtzCamera(host=host, port=port)
while True:
    with open(out + ".tmp", "w") as f:
        json.dump(cam.state, f)
    os.replace(out + ".tmp", out)
    time.sleep(0.2)
