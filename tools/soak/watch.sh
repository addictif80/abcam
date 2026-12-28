#!/usr/bin/env bash
# Observateur de l'essai de 72 h : LECTURE SEULE. Ajoute une ligne par minute à un journal (état des services, caméras, disque, âge du dernier segment).
# Ne modifie rien, ne coupe rien. À lancer dans tmux/screen sur la VM :   tools/soak/watch.sh /var/tmp/essai72h.log
# Les coupures (réseau, redémarrage, disque plein) se font à la main, selon docs/ESSAI_72H.md ; ce journal sert à constater ce qui s'est passé.
set -u
LOG="${1:-/var/tmp/essai72h.log}"
SOCK="${NVR_CORE_SOCK:-/run/nvr-core/core.sock}"
STORAGE="${NVR_STORAGE:-/mnt/nvr}"
INTERVAL="${NVR_WATCH_INTERVAL:-60}"
ONCE="${NVR_WATCH_ONCE:-0}"
UNITS="go2rtc nvr-core nvr-queue nvr-notifier nginx mariadb fail2ban"
while :; do
  ts="$(date -u +%FT%TZ)"
  svc=""; for u in $UNITS; do svc="$svc $u=$(systemctl is-active "$u" 2>/dev/null || echo ?)"; done
  disk="$(df -B1 --output=avail,pcent "$STORAGE" 2>/dev/null | tail -1 | awk '{printf "libre=%.1fGo utilise=%s", $1/1073741824, $2}')"
  mnt="absent"; mountpoint -q "$STORAGE" && mnt="monte"
  cams="$(curl -s --max-time 5 --unix-socket "$SOCK" http://x/rec/status 2>/dev/null | python3 -c '
import json, sys, time
try:
    d = json.load(sys.stdin)
except Exception:
    print("nvr-core=injoignable"); sys.exit()
out = []
for cid, c in sorted((d.get("cameras") or d.get("recorders") or {}).items(), key=lambda kv: str(kv[0])):
    out.append("cam%s=%s/r%s" % (cid, c.get("state", "?"), c.get("restarts", "?")))
print("nvr-core=ok " + " ".join(out))
' 2>/dev/null || echo 'nvr-core=?')"
  hz="$(curl -sk --max-time 5 https://127.0.0.1/healthz 2>/dev/null | head -c 40 || true)"
  echo "$ts mnt=$mnt $disk $cams panneau=${hz:-injoignable} |$svc" >> "$LOG"
  [ "$ONCE" = 1 ] && break
  sleep "$INTERVAL"
done
