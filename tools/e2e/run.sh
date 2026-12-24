#!/usr/bin/env bash
# Essai de bout en bout : Nginx + PHP-FPM + go2rtc + fausse caméra H.264 + vrai navigateur (Playwright/Chromium).
# Prérequis : nginx, php-fpm, ffmpeg, node+playwright. Usage : NVR_GO2RTC_BIN=... NVR_PY=.../venv/bin/python tools/e2e/run.sh
set -euo pipefail
R="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
: "${NVR_GO2RTC_BIN:?}"; : "${NVR_PY:?}"
W="$(mktemp -d)"; export W
FPM_BIN="$(ls /usr/sbin/php-fpm* | head -1)"
cleanup() { nginx -s stop -c "$W/nginx.conf" >/dev/null 2>&1 || true; [ -f "$W/fpm.pid" ] && kill "$(cat "$W/fpm.pid")" 2>/dev/null || true; kill $(jobs -p) 2>/dev/null || true; pkill -f "$W/" 2>/dev/null || true; }
trap cleanup EXIT
mkdir -p "$W/keys" "$W/tls" /run/php

# Application (SQLite, sessions fichiers)
cd "$R/app"
export DB_CONNECTION=sqlite DB_DATABASE="$W/db.sqlite" SESSION_DRIVER=file CACHE_STORE=file APP_ENV=local NVR_KEY_DIR="$W/keys"
touch "$W/db.sqlite"; php artisan migrate --force -q
php -r 'require "vendor/autoload.php"; $app=require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
App\Support\Crypto::fromConfig()->ensureKey(); App\Support\Settings::set("setup_done","1"); App\Support\Settings::set("domain","localhost");
foreach (["adm"=>"admin","vue"=>"viewer"] as $l=>$r) { $u=App\Models\User::create(["login"=>$l,"name"=>$l,"role"=>$r,"password"=>"un-mot-de-passe-long"]); $s=App\Support\Totp::generateSecret(); $u->setTotpSecret($s); file_put_contents(getenv("W")."/sec_$l",$s); }
foreach ([["Entrée","192.168.1.21"],["Jardin","192.168.1.22"]] as [$n,$ip]) { App\Models\Camera::create(["name"=>$n,"ip"=>$ip,"credentials"=>"x"]); }'

# Fausse caméra + go2rtc (flux 1 et 2 pointent vers la fausse caméra)
"$R/tools/fake_camera.py" --go2rtc "$NVR_GO2RTC_BIN" --port 8564 --workdir "$W/cam" >/dev/null 2>&1 &
"$NVR_PY" - <<PY > "$W/g.json"
import sys; sys.path.insert(0, "$R/core")
from nvr_core.go2rtc import render_config
s={}
for i in (1,2):
    s[f"cam{i}_main"]="rtsp://127.0.0.1:8564/stream1"; s[f"cam{i}_sub"]="rtsp://127.0.0.1:8564/stream2"
print(render_config(s,"$W/g.sock",["127.0.0.1"],webrtc_port=18555,rtsp_listen="127.0.0.1:18554"))
PY
"$NVR_GO2RTC_BIN" -config "$(cat "$W/g.json")" >/dev/null 2>&1 &
for _ in $(seq 50); do [ -S "$W/g.sock" ] && break; sleep 0.1; done; chmod 0777 "$W/g.sock"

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
sed -e "s#/etc/nvr/tls/internal.crt#$W/tls/c#; s#/etc/nvr/tls/internal.key#$W/tls/k#; s#/etc/nginx/nvr-trusted-proxies.conf#$W/proxies.conf#g; s#/mnt/nvr/rec/#$W/#; s#/opt/nvr/app/public#$R/app/public#; s#unix:/run/nvr/go2rtc.sock#unix:$W/g.sock#; s#include fastcgi_params;#include $W/fastcgi_params;#; /listen \[::\]/d; /http2 on/d" "$R/deploy/nginx/nvr.conf" > "$W/site.conf"
cat > "$W/nginx.conf" <<EOC
user root; pid $W/n.pid; error_log $W/err.log; events{}
http { include /etc/nginx/mime.types; access_log off; client_body_temp_path $W/t1; proxy_temp_path $W/t2; fastcgi_temp_path $W/t3; uwsgi_temp_path $W/t4; scgi_temp_path $W/t5; include $W/site.conf; }
EOC
nginx -c "$W/nginx.conf"; sleep 1
cd "$R/tools/e2e"; node live.js
