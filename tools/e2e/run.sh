#!/usr/bin/env bash
# Essai de bout en bout : Nginx + PHP-FPM + go2rtc + fausse caméra H.264 + vrai navigateur (Playwright/Chromium).
# Prérequis : nginx, php-fpm, ffmpeg, node+playwright. Usage : NVR_GO2RTC_BIN=... NVR_PY=.../venv/bin/python tools/e2e/run.sh
set -euo pipefail
R="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
: "${NVR_GO2RTC_BIN:?}"; : "${NVR_PY:?}"
W="$(mktemp -d)"; export W
FPM_BIN="$(ls /usr/sbin/php-fpm* | head -1)"
cleanup() { for f in queue notifier; do [ -f "$W/$f.pid" ] && kill "$(cat "$W/$f.pid")" 2>/dev/null || true; done; pkill -f "$W/push" 2>/dev/null || true; pkill -f "$W/ai" 2>/dev/null || true; [ -f "$W/core.pid" ] && kill "$(cat "$W/core.pid")" 2>/dev/null || true; ip addr del 192.168.77.5/32 dev lo 2>/dev/null || true; ip addr del 192.168.77.6/32 dev lo 2>/dev/null || true; nginx -s stop -c "$W/nginx.conf" >/dev/null 2>&1 || true; [ -f "$W/fpm.pid" ] && kill "$(cat "$W/fpm.pid")" 2>/dev/null || true; kill $(jobs -p) 2>/dev/null || true; pkill -f "$W/" 2>/dev/null || true; }
trap '[ -n "${SMB_DIR:-}" ] && "$R/tools/smb/smbd.sh" stop "$SMB_DIR" 2>/dev/null; cleanup' EXIT
mkdir -p "$W/keys" "$W/tls" "$W/vol/rec" /run/php
echo x > "$W/vol/.nvr-volume"
head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n' > "$W/integrity.key"; export NVR_INTEGRITY_KEY="$W/integrity.key"   # journal d'intégrité actif pendant les essais
# Deux adresses PRIVÉES (RFC 1918) sur lo : le service nvr-core refuse (à raison) les caméras en 127.x
ip addr add 192.168.77.5/32 dev lo; ip addr add 192.168.77.6/32 dev lo
echo '{"scan_subnets": ["192.168.77.0/24"]}' > "$W/runtime.json"

# Application (SQLite, sessions fichiers)
if [ "${E2E_AI:-0}" = "1" ]; then   # fournisseur 1min.ai simulé (tools/ai) ; seul moyen de changer l'adresse du fournisseur : cette variable d'essai
  export NVR_AI_BASE_URL=http://127.0.0.1:8480
  (setsid python3 "$R/tools/ai/fake_1min.py" --dir "$W/ai" --port 8480 >"$W/ai.log" 2>&1 &)
  for _ in $(seq 50); do [ -f "$W/ai/ready" ] && break; sleep 0.2; done
fi
cd "$R/app"
if [ "${E2E_PUSH:-0}" = "1" ]; then export NVR_NOTIFY_WINDOW=${NVR_NOTIFY_WINDOW:-120} NVR_PUSH_EXTRA_HOSTS=push.test.local NVR_PUSH_VERIFY_TLS=0 no_proxy="push.test.local,${no_proxy:-}" NO_PROXY="push.test.local,${NO_PROXY:-}"; fi
mkdir -p "$W/upd" "$W/updreq"; export NVR_UPDATE_STATE_DIR="$W/upd" NVR_UPDATE_REQ_DIR="$W/updreq"
export NVR_LDAP_RECHECK=${NVR_LDAP_RECHECK:-120} DB_CONNECTION=sqlite DB_DATABASE="$W/db.sqlite" SESSION_DRIVER=file CACHE_STORE=file APP_ENV=local NVR_KEY_DIR="$W/keys" NVR_CORE_SOCKET="$W/core.sock"
touch "$W/db.sqlite"; php artisan migrate --force -q
php -r 'require "vendor/autoload.php"; $app=require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
App\Support\Crypto::fromConfig()->ensureKey(); App\Support\Settings::set("setup_done","1"); App\Support\Settings::set("domain","localhost");
foreach (["adm"=>"admin","vue"=>"viewer"] as $l=>$r) { $u=App\Models\User::create(["login"=>$l,"name"=>$l,"role"=>$r,"password"=>"un-mot-de-passe-long"]); $s=App\Support\Totp::generateSecret(); $u->setTotpSecret($s); file_put_contents(getenv("W")."/sec_$l",$s); }
foreach ([["Entrée","192.168.77.5"],["Jardin","192.168.77.6"]] as [$n,$ip]) { $c=App\Models\Camera::create(["name"=>$n,"ip"=>$ip,"credentials"=>"x"]); $c->setCredentials("cam","secret"); }'

if [ "${E2E_SEED:-0}" = "1" ]; then php "$R/tools/e2e/seed_stats.php"; fi

# Fausse caméra + go2rtc (flux 1 et 2 pointent vers la fausse caméra)
if [ -n "${E2E_FACE_IMAGE:-}" ]; then   # scène avec UN visage (image fournie par l'essai, jamais dans le dépôt) ; un carré blanc qui va et vient en bas pendant 4 s sur 12 = mouvement (donc un événement par boucle) sans toucher au visage
  for k in main:1280:720 sub:640:360; do IFS=: read -r kn kw kh <<< "$k"; ffmpeg -hide_banner -loglevel error -y -loop 1 -framerate 10 -t 12 -i "$E2E_FACE_IMAGE" -filter_complex "[0:v]scale=-2:$kh,pad=$kw:$kh:(ow-iw)/2:0:black[bg];color=c=white:s=$((kh/6))x$((kh/6)):r=10[b];[bg][b]overlay=x='(W-w)*abs(sin(t))':y=H-h-4:shortest=1:enable='lt(t,4)',format=yuv420p" -c:v libx264 -preset ultrafast -g 10 "$W/scene_$kn.mp4"; done
else python3 "$R/tools/make_scene.py" "$W/scene_main.mp4" "$W/scene_sub.mp4"; fi
"$R/tools/fake_camera.py" --go2rtc "$NVR_GO2RTC_BIN" --host 0.0.0.0 --port 554 --workdir "$W/cam" --scene-main "$W/scene_main.mp4" --scene-sub "$W/scene_sub.mp4" ${E2E_AUDIO:+--audio} >/dev/null 2>&1 &
python3 "$R/tools/e2e/fake_onvif.py" 0.0.0.0 2020 "$W/onvif_state.json" >/dev/null 2>&1 &
"$NVR_PY" - <<PY > "$W/g.json"
import sys; sys.path.insert(0, "$R/core")
from nvr_core.go2rtc import render_config
print(render_config({},"$W/g.sock",["127.0.0.1"],webrtc_port=18555,rtsp_listen="127.0.0.1:18554"))
PY
"$NVR_GO2RTC_BIN" -config "$(cat "$W/g.json")" >/dev/null 2>&1 &
for _ in $(seq 50); do [ -S "$W/g.sock" ] && break; sleep 0.1; done; chmod 0777 "$W/g.sock"
# nvr-core réel (socket Unix) + synchronisation des caméras comme en production
(cd "$R/core" && NVR_CORE_SOCKET="$W/core.sock" NVR_RUNTIME_JSON="$W/runtime.json" NVR_GO2RTC_SOCKET="$W/g.sock" NVR_STORAGE_ROOT="$W/vol" NVR_REQUIRE_MOUNT=0 NVR_DB="sqlite:$W/db.sqlite" NVR_RTSP_PORT=18554 NVR_SEGMENT_SECONDS=3 NVR_RING_DIR="$W/ring" "$NVR_PY" -m nvr_core >/dev/null 2>&1 & echo $! > "$W/core.pid")
for _ in $(seq 50); do [ -S "$W/core.sock" ] && break; sleep 0.1; done
(cd "$R/app" && php artisan nvr:sync-cameras)

# PHP-FPM + Nginx (configuration de production, chemins adaptés)
cat > "$W/fpm.conf" <<EOC
[global]
pid = $W/fpm.pid
error_log = $W/fpm.log
daemonize = yes
[nvr]
user = root
group = root
listen = /run/php/nvr.sock
listen.mode = 0666
pm = static
pm.max_children = 4
clear_env = no
catch_workers_output = yes
EOC
"$FPM_BIN" -R -y "$W/fpm.conf"
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=localhost -keyout "$W/tls/k" -out "$W/tls/c" 2>/dev/null
echo "set_real_ip_from 127.0.0.1;" > "$W/proxies.conf"; cp /etc/nginx/fastcgi_params "$W/"
sed -e "s#/etc/nvr/tls/internal.crt#$W/tls/c#; s#/etc/nvr/tls/internal.key#$W/tls/k#; s#/etc/nginx/nvr-trusted-proxies.conf#$W/proxies.conf#g; s#rate=10r/m#rate=10r/s#; s#/mnt/nvr/rec/#$W/vol/rec/#; s#/mnt/nvr/ev/#$W/vol/ev/#; s#/mnt/nvr/faces/#$W/vol/faces/#; s#/opt/nvr/app/public#$R/app/public#; s#unix:/run/nvr/go2rtc.sock#unix:$W/g.sock#; s#include fastcgi_params;#include $W/fastcgi_params;#; /listen \[::\]/d; /http2 on/d" "$R/deploy/nginx/nvr.conf" > "$W/site.conf"
cat > "$W/nginx.conf" <<EOC
user root; pid $W/n.pid; error_log $W/err.log; events{}
http { include /etc/nginx/mime.types; access_log off; client_body_temp_path $W/t1; proxy_temp_path $W/t2; fastcgi_temp_path $W/t3; uwsgi_temp_path $W/t4; scgi_temp_path $W/t5; include $W/site.conf; }
EOC
nginx -c "$W/nginx.conf"; sleep 1
if [ "${E2E_PUSH:-0}" = "1" ]; then   # service de notification simulé + file d'attente + service de notifications (voir tools/push)
  (setsid python3 "$R/tools/push/fake_push.py" --dir "$W/push" --port 8443 >"$W/push.log" 2>&1 &)
  for _ in $(seq 50); do [ -f "$W/push/ready" ] && break; sleep 0.2; done
  (cd "$R/app" && setsid php artisan queue:work --sleep=1 --tries=3 >"$W/queue.log" 2>&1 & echo $! > "$W/queue.pid")
  (cd "$R/app" && setsid php artisan nvr:notifier --max-time=900 >"$W/notifier.log" 2>&1 & echo $! > "$W/notifier.pid")
fi
if [ "${E2E_AUTH:-0}" = "1" ]; then   # annuaire LDAP réel + SMTP réel de test (voir tools/ldap, tools/smtp)
  "$R/tools/ldap/slapd.sh" start "$W/ldap" >/dev/null
  (setsid "$NVR_PY" "$R/tools/smtp/fake_smtp.py" --dir "$W/smtp" >"$W/smtp.log" 2>&1 &)
  for _ in $(seq 50); do [ -f "$W/smtp/ready" ] && break; sleep 0.2; done
fi
if [ "${E2E_SMB:-0}" = "1" ]; then   # vrai serveur Samba de test (tools/smb) : destination de la copie hors site
  export SMB_PORT=$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1])'); export SMB_DIR="$W/smb"
  "$R/tools/smb/smbd.sh" start "$SMB_DIR" "$SMB_PORT" >/dev/null
fi
cd "$R/tools/e2e"; node "${E2E_SCRIPT:-live.js}"
