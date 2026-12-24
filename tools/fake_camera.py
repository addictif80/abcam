#!/usr/bin/env python3
"""Fausse caméra RTSP pour les tests : une instance go2rtc locale qui publie un motif de test FFmpeg
(stream1 = principal, stream2 = secondaire) sur un port RTSP donné. Usage de test uniquement.
  tools/fake_camera.py --go2rtc /chemin/go2rtc --port 8564 --workdir /tmp/fakecam1
"""
import argparse
import os
import subprocess
import sys
import textwrap

FF = ("exec:ffmpeg -hide_banner -loglevel error -re -f lavfi -i testsrc2=size={size}:rate={fps} "
      "-f lavfi -i sine=frequency=440 -c:v libx264 -preset ultrafast -tune zerolatency -g {fps} -pix_fmt yuv420p "
      "-c:a pcm_alaw -ar 8000 -ac 1 -f rtsp {{output}}")


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("--go2rtc", required=True)
    ap.add_argument("--port", type=int, default=8564)
    ap.add_argument("--host", default="127.0.0.1")
    ap.add_argument("--workdir", required=True)
    a = ap.parse_args()
    os.makedirs(a.workdir, exist_ok=True)
    cfg = textwrap.dedent(f"""\
        api:
          listen: ""
        rtsp:
          listen: {a.host}:{a.port}
        webrtc:
          listen: ""
        streams:
          stream1: {FF.format(size="1280x720", fps=15)}
          stream2: {FF.format(size="640x360", fps=10)}
        """)
    path = os.path.join(a.workdir, "go2rtc.yaml")
    with open(path, "w") as f:
        f.write(cfg)
    os.execv(a.go2rtc, [a.go2rtc, "-config", path])


if __name__ == "__main__":
    sys.exit(main())
