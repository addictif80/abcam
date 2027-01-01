#!/usr/bin/env bash
# Installation / mise en conformité idempotente du NVR sur Debian 13. À lancer en root :
#   sudo NVR_REF=main ./install.sh        (NVR_REF = tag vX.Y.Z en production)
# Rejouable sans risque : ne remplace jamais une clé, un secret, la base ni un réglage existant.
set -euo pipefail
umask 022   # le code et le venv doivent être lisibles par les utilisateurs de service ; les secrets sont restreints explicitement

REPO_URL="${NVR_REPO_URL:-https://github.com/addictif80/abcam}"
# Version à installer : NVR_REF (tag vX.Y.Z ou branche) ; à défaut, CELLE DÉJÀ INSTALLÉE (un tag ou une branche), pour qu'un simple « ./install.sh » de remise en conformité ne change pas de version.
REF="${NVR_REF:-}"
if [ -z "$REF" ] && [ -d /opt/nvr/src/.git ]; then
  REF="$(git -C /opt/nvr/src symbolic-ref --short -q HEAD 2>/dev/null || git -C /opt/nvr/src describe --exact-match --tags HEAD 2>/dev/null || true)"     # une branche suivie d'abord, sinon le tag installé
fi
REF="${REF:-main}"
SRC=/opt/nvr/src
STORAGE=/mnt/nvr

log()  { printf '\033[1;34m[nvr]\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33m[nvr] ATTENTION :\033[0m %s\n' "$*" >&2; }
die()  { printf '\033[1;31m[nvr] ERREUR :\033[0m %s\n' "$*" >&2; exit 1; }

[ "$(id -u)" -eq 0 ] || die "à lancer en root"
. /etc/os-release
[ "${ID:-}" = debian ] && [ "${VERSION_ID:-}" = 13 ] || die "Debian 13 requis (détecté : ${PRETTY_NAME:-inconnu})"
[ "$(uname -m)" = x86_64 ] && ARCH=amd64 || { [ "$(uname -m)" = aarch64 ] && ARCH=arm64 || die "architecture non prise en charge"; }

# --- Paquets Debian -----------------------------------------------------------
log "Paquets Debian"
export DEBIAN_FRONTEND=noninteractive
apt-get update
apt-get install -y --no-install-recommends \
  nginx mariadb-server ffmpeg git curl ca-certificates openssl unzip rsync \
  php8.4-fpm php8.4-cli php8.4-mysql php8.4-mbstring php8.4-xml php8.4-curl php8.4-intl php8.4-zip php8.4-bcmath \
  composer python3 python3-venv python3-pip nftables fail2ban iproute2 tzdata mariadb-client

# --- Utilisateurs système (un par service) -------------------------------------
log "Utilisateurs et groupes"
for g in nvr-secrets nvr-stream; do getent group "$g" >/dev/null || groupadd --system "$g"; done
for u in nvr-web nvr-core nvr-go2rtc nvr-dump; do
  id "$u" >/dev/null 2>&1 || useradd --system --no-create-home --shell /usr/sbin/nologin --user-group "$u"
done
usermod -aG nvr-secrets,nvr-core nvr-web; usermod -aG nvr-secrets,nvr-stream nvr-core; usermod -aG nvr-stream www-data
usermod -aG nvr-secrets nvr-dump                  # lecture seule de la configuration et des clés (export nocturne)

install -d -m 0750 -o root -g nvr-secrets /etc/nvr /etc/nvr/secrets
install -d -m 0750 -o root -g nvr-secrets /etc/nvr/secrets/keys
# Clé de chiffrement créée ici (root) : le processus web ne fait que la lire, jamais ne l'écrit. Jamais remplacée.
if [ ! -f /etc/nvr/secrets/keys/k1.key ]; then
  (umask 077; head -c 32 /dev/urandom > /etc/nvr/secrets/keys/k1.key)
  chown root:nvr-secrets /etc/nvr/secrets/keys/k1.key; chmod 0640 /etc/nvr/secrets/keys/k1.key
fi
# Clé du journal d'intégrité des enregistrements (HMAC) : hors base, créée une fois, jamais remplacée. Perdue, elle rend le journal invérifiable.
if [ ! -f /etc/nvr/secrets/integrity.key ]; then
  (umask 077; head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n' > /etc/nvr/secrets/integrity.key)
  chown root:nvr-secrets /etc/nvr/secrets/integrity.key; chmod 0640 /etc/nvr/secrets/integrity.key
fi
install -d -m 0750 -o root -g root /etc/nvr/tls
install -d -m 0755 /opt/nvr
install -d -m 0750 -o nvr-web -g nvr-web /var/lib/nvr/pending /var/lib/nvr/setup
install -d -m 0750 -o nvr-core -g nvr-stream /var/lib/nvr/go2rtc
chgrp nvr-web /var/lib/nvr; chmod 0751 /var/lib/nvr
# Exports nocturnes (base, configuration) : déposés par nvr-dump, lus puis chiffrés et envoyés hors site par nvr-core. Droits du groupe nvr-core en lecture seule ; on n'en garde que 3.
# Le bit « setgid » (2750) est ESSENTIEL : les fichiers déposés par nvr-dump prennent alors le groupe du dossier (nvr-core) et nvr-core peut les lire pour les envoyer hors site.
# Sans lui, ils prennent le groupe de nvr-dump et restent illisibles par nvr-core : « aucune exportation de la base envoyée ».
install -d -m 2750 -o nvr-dump -g nvr-core /var/lib/nvr/dumps
find /var/lib/nvr/dumps -maxdepth 1 -type f ! -group nvr-core -exec chgrp nvr-core {} + 2>/dev/null || true       # exports déjà déposés avant la correction
# Mises à jour : l'état est écrit par le service ROOT nvr-update (lisible par le panneau, jamais de secret) ; le panneau ne fait que déposer une demande dans update-req (surveillée par systemd).
install -d -m 0750 -o root -g nvr-web /var/lib/nvr/update
install -d -m 0700 -o nvr-web -g nvr-web /var/lib/nvr/update-req
install -d -m 0750 -o root -g root /var/log/nvr /var/backups/nvr

# --- Code ---------------------------------------------------------------------
log "Code ($REF)"
if [ -d "$SRC/.git" ]; then
  git -C "$SRC" fetch --quiet --tags origin
else
  git clone --quiet "$REPO_URL" "$SRC"
fi
git -C "$SRC" checkout --quiet "$REF" 2>/dev/null || die "version « $REF » introuvable dans le dépôt : lancez « NVR_REF=<tag vX.Y.Z ou branche> ./install.sh »"
if git -C "$SRC" show-ref --verify --quiet "refs/remotes/origin/$REF"; then git -C "$SRC" merge --quiet --ff-only "origin/$REF"; fi
ln -sfn "$SRC/app" /opt/nvr/app
chmod 0755 /opt/nvr
chown -R root:root "$SRC"; chmod -R u=rwX,go=rX "$SRC"

# --- go2rtc : version figée + SHA-256 vérifié -----------------------------------
log "go2rtc"
# shellcheck disable=SC1091
. "$SRC/packaging/pins.env"
want="$(eval echo "\${GO2RTC_SHA256_${ARCH}}")"
if ! { [ -x /usr/local/bin/go2rtc ] && [ "$(sha256sum /usr/local/bin/go2rtc | cut -d' ' -f1)" = "$want" ]; }; then
  tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT
  curl -fsSL --proto '=https' -o "$tmp/go2rtc" "$GO2RTC_URL_BASE/$GO2RTC_VERSION/go2rtc_linux_${ARCH}"
  [ "$(sha256sum "$tmp/go2rtc" | cut -d' ' -f1)" = "$want" ] || die "somme SHA-256 de go2rtc incorrecte : installation refusée"
  install -m 0755 -o root -g root "$tmp/go2rtc" /usr/local/bin/go2rtc
fi

# --- Python (venv) --------------------------------------------------------------
log "Python"
[ -x /opt/nvr/venv/bin/python ] || python3 -m venv /opt/nvr/venv
# Dépendances Python : versions FIGÉES et empreintes SHA-256 vérifiées (core/requirements.lock) ; aucune résolution « la plus récente » au moment de l'installation.
/opt/nvr/venv/bin/pip install --quiet --require-hashes --no-deps -r "$SRC/core/requirements.lock"
/opt/nvr/venv/bin/pip install --quiet --no-deps --upgrade "$SRC/core"
chmod -R go=rX /opt/nvr/venv

# --- Modèles locaux : visages (OpenCV Zoo : YuNet = MIT, SFace = Apache-2.0) et détection d'objets (YOLOX, Apache-2.0) : fichiers figés, vérifiés par SOMME DE CONTRÔLE avant usage ---
# Les fonctions restent désactivées tant qu'elles ne sont pas activées dans le panneau ; sans ces fichiers elles sont simplement indisponibles (rien d'autre n'est affecté).
log "Modèles locaux (visages, détection d'objets)"
install -d -m 0755 /opt/nvr/models
fetch_model() {   # nom somme-sha256 url
  local f="/opt/nvr/models/$1"
  if [ -f "$f" ] && [ "$(sha256sum "$f" | cut -d' ' -f1)" = "$2" ]; then return 0; fi
  if curl -fsSL --retry 3 --max-time 300 -o "$f.part" "$3" && [ "$(sha256sum "$f.part" | cut -d' ' -f1)" = "$2" ]; then mv "$f.part" "$f"; chmod 0644 "$f"
  else rm -f "$f.part"; warn "modèle $1 non installé (réseau ou somme de contrôle différente) : la fonction qui l'utilise (${4:-visages}) restera indisponible."; return 1; fi
}
fetch_model face_detection_yunet_2023mar.onnx 8f2383e4dd3cfbb4553ea8718107fc0423210dc964f9f4280604804ed2552fa4 "https://media.githubusercontent.com/media/opencv/opencv_zoo/main/models/face_detection_yunet/face_detection_yunet_2023mar.onnx" || true
fetch_model face_recognition_sface_2021dec.onnx 0ba9fbfa01b5270c96627c4ef784da859931e02f04419c829e83484087c34e79 "https://media.githubusercontent.com/media/opencv/opencv_zoo/main/models/face_recognition_sface/face_recognition_sface_2021dec.onnx" || true
# YOLOX 0.1.1rc0 (Megvii, Apache-2.0) : IA locale (personne, véhicule, animal). « s » = précis (36 Mo), « tiny » = léger (20 Mo). Mêmes sommes de contrôle que core/nvr_core/localai.py.
fetch_model yolox_s.onnx c5c2d13e59ae883e6af3b45daea64af4833a4951c92d116ec270d9ddbe998063 "https://github.com/Megvii-BaseDetection/YOLOX/releases/download/0.1.1rc0/yolox_s.onnx" "IA locale" || true
fetch_model yolox_tiny.onnx 427cc366d34e27ff7a03e2899b5e3671425c262ea2291f88bb942bc1cc70b0f7 "https://github.com/Megvii-BaseDetection/YOLOX/releases/download/0.1.1rc0/yolox_tiny.onnx" "IA locale" || true

# --- Base de données (socket Unix, authentification par utilisateur système) -----
log "MariaDB"
cat > /etc/mysql/mariadb.conf.d/99-nvr.cnf <<'CNF'
[mysqld]
skip-networking
character-set-server = utf8mb4
collation-server = utf8mb4_unicode_ci
CNF
systemctl enable --now mariadb >/dev/null
systemctl restart mariadb
mariadb -e "CREATE DATABASE IF NOT EXISTS nvr CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'nvr-web'@'localhost' IDENTIFIED VIA unix_socket;
GRANT ALL PRIVILEGES ON nvr.* TO 'nvr-web'@'localhost'; FLUSH PRIVILEGES;"

# --- Application Laravel ---------------------------------------------------------
log "Laravel"
APP=/opt/nvr/app
install -d -m 0750 -o nvr-web -g nvr-web "$APP/storage" "$APP/bootstrap/cache"
chown -R nvr-web:nvr-web "$APP/storage" "$APP/bootstrap/cache"
(cd "$APP" && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --optimize-autoloader --quiet)
chmod -R go=rX "$SRC/app/vendor"
chown -R nvr-web:nvr-web "$APP/bootstrap/cache" "$APP/storage"   # composer (root) y a créé des fichiers
if [ ! -f /etc/nvr/app.env ]; then
  cat > /etc/nvr/app.env <<ENV
APP_NAME=NVR
APP_ENV=production
APP_DEBUG=false
APP_URL=https://localhost
APP_LOCALE=fr
APP_TIMEZONE=UTC
LOG_CHANNEL=stderr
DB_CONNECTION=mariadb
DB_SOCKET=/run/mysqld/mysqld.sock
DB_DATABASE=nvr
DB_USERNAME=nvr-web
DB_PASSWORD=
SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
QUEUE_CONNECTION=database
CACHE_STORE=database
NVR_KEY_DIR=/etc/nvr/secrets/keys
NVR_SETUP_TOKEN_FILE=/var/lib/nvr/setup/setup.token
NVR_PENDING_DIR=/var/lib/nvr/pending
NVR_STORAGE_ROOT=$STORAGE
NVR_REQUIRE_MOUNT=${NVR_REQUIRE_MOUNT:-1}
ENV
  chown root:nvr-web /etc/nvr/app.env; chmod 0640 /etc/nvr/app.env
fi
# Variables ajoutées/corrigées après coup : appliquées aussi aux installations existantes.
set_env() { if grep -q "^$1=" /etc/nvr/app.env; then sed -i "s#^$1=.*#$1=$2#" /etc/nvr/app.env; else echo "$1=$2" >> /etc/nvr/app.env; fi; }
set_env NVR_SETUP_TOKEN_FILE /var/lib/nvr/setup/setup.token
set_env NVR_CORE_SOCKET /run/nvr-core/core.sock
ln -sfn /etc/nvr/app.env "$APP/.env"
if ! grep -q '^APP_KEY=base64' /etc/nvr/app.env; then
  key="base64:$(openssl rand -base64 32)"
  chmod 0660 /etc/nvr/app.env; echo "APP_KEY=$key" >> /etc/nvr/app.env; chmod 0640 /etc/nvr/app.env
fi
# Commande d'administration : toujours en tant que nvr-web (jamais root, pour ne pas créer de fichiers inaccessibles au service).
cat > /usr/local/bin/nvr-admin <<'WRAP'
#!/bin/sh
exec runuser -u nvr-web -- php /opt/nvr/app/artisan "$@"
WRAP
chmod 0755 /usr/local/bin/nvr-admin
runuser -u nvr-web -- php "$APP/artisan" migrate --force --no-interaction
runuser -u nvr-web -- php "$APP/artisan" nvr:stats-rollup --backfill >/dev/null 2>&1 || true     # cumuls statistiques : rattrapage unique (sans effet si un historique existe)
runuser -u nvr-web -- php "$APP/artisan" config:cache
runuser -u nvr-web -- php "$APP/artisan" route:cache

# nvr-core (enregistrement) : compte MariaDB distinct, authentification par utilisateur système, droits MINIMAUX.
mariadb -e "CREATE USER IF NOT EXISTS 'nvr-core'@'localhost' IDENTIFIED VIA unix_socket;
REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'nvr-core'@'localhost';
GRANT SELECT ON nvr.cameras TO 'nvr-core'@'localhost';
GRANT SELECT ON nvr.settings TO 'nvr-core'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON nvr.segments TO 'nvr-core'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON nvr.events TO 'nvr-core'@'localhost';
GRANT SELECT, UPDATE, DELETE ON nvr.exports TO 'nvr-core'@'localhost';
GRANT SELECT, INSERT ON nvr.integrity_log TO 'nvr-core'@'localhost';
CREATE USER IF NOT EXISTS 'nvr-dump'@'localhost' IDENTIFIED VIA unix_socket;
REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'nvr-dump'@'localhost';
GRANT SELECT, SHOW VIEW, TRIGGER, EVENT, LOCK TABLES ON nvr.* TO 'nvr-dump'@'localhost';
GRANT SELECT, INSERT, UPDATE ON nvr.offsite_files TO 'nvr-core'@'localhost';
GRANT SELECT, INSERT, UPDATE ON nvr.offsite_state TO 'nvr-core'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON nvr.persons TO 'nvr-core'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON nvr.face_samples TO 'nvr-core'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON nvr.face_sightings TO 'nvr-core'@'localhost';
GRANT SELECT, INSERT, UPDATE ON nvr.ai_usage TO 'nvr-core'@'localhost';
GRANT SELECT, INSERT, DELETE ON nvr.ai_log TO 'nvr-core'@'localhost';
GRANT SELECT, INSERT, UPDATE ON nvr.ai_state TO 'nvr-core'@'localhost';
FLUSH PRIVILEGES;"

# --- PHP-FPM, Nginx, TLS interne --------------------------------------------------
log "PHP-FPM / Nginx"
install -m 0644 "$SRC/deploy/php/nvr.pool.conf" /etc/php/8.4/fpm/pool.d/nvr.conf
[ -f /etc/php/8.4/fpm/pool.d/www.conf ] && mv /etc/php/8.4/fpm/pool.d/www.conf /etc/php/8.4/fpm/pool.d/www.conf.disabled
if [ ! -f /etc/nvr/tls/internal.crt ]; then
  openssl req -x509 -newkey rsa:3072 -nodes -days 3650 -subj "/CN=nvr.internal" \
    -keyout /etc/nvr/tls/internal.key -out /etc/nvr/tls/internal.crt 2>/dev/null
  chmod 0600 /etc/nvr/tls/internal.key
fi
[ -f /etc/nginx/nvr-trusted-proxies.conf ] || echo "# aucun proxy de confiance : renseigné par l'assistant d'installation" > /etc/nginx/nvr-trusted-proxies.conf
rm -f /etc/nginx/sites-enabled/default
# Un « reload » de Nginx peut être REFUSÉ en silence (ex. clé d'une zone limit_req modifiée) tout en renvoyant succès :
# on redémarre donc quand la configuration change, et on contrôle ensuite le journal.
NGX_CHANGED=0
cmp -s "$SRC/deploy/nginx/nvr.conf" /etc/nginx/conf.d/nvr.conf 2>/dev/null || NGX_CHANGED=1
install -m 0644 "$SRC/deploy/nginx/nvr.conf" /etc/nginx/conf.d/nvr.conf
nginx -t
systemctl enable --now php8.4-fpm nginx >/dev/null
# restart (et non reload) : nvr-web vient peut-être de rejoindre le groupe nvr-core (accès au socket de nvr-core)
systemctl restart php8.4-fpm
if [ "$NGX_CHANGED" = 1 ]; then systemctl restart nginx; else systemctl reload nginx; fi
sleep 1
if journalctl -u nginx --since "-20s" --no-pager 2>/dev/null | grep -q "\[emerg\]" || tail -n 3 /var/log/nginx/error.log 2>/dev/null | grep -q "\[emerg\]"; then
  warn "Nginx a signalé une erreur au rechargement : voir /var/log/nginx/error.log"
fi
code="$(curl -ks -o /dev/null -w '%{http_code}' https://localhost/healthz || true)"
[ "$code" = 200 ] || die "Nginx ne répond pas correctement (/healthz = $code)"

# --- Stockage -----------------------------------------------------------------------
# NVR_REQUIRE_MOUNT=0 : un seul disque, /mnt/nvr est un simple dossier (le témoin suffit). Défaut : montage exigé.
REQUIRE_MOUNT="${NVR_REQUIRE_MOUNT:-1}"
if [ -f /etc/nvr/core.env ] && [ -z "${NVR_REQUIRE_MOUNT:-}" ]; then
  REQUIRE_MOUNT="$(sed -n 's/^NVR_REQUIRE_MOUNT=//p' /etc/nvr/core.env | head -1)"; REQUIRE_MOUNT="${REQUIRE_MOUNT:-1}"
fi
if [ "$REQUIRE_MOUNT" = 0 ]; then
  warn "NVR_REQUIRE_MOUNT=0 : $STORAGE est un simple dossier du disque système. Prévoyez le seuil d'espace libre (phase 2)."
  install -d -m 0755 "$STORAGE"
fi
if [ "$REQUIRE_MOUNT" = 0 ] || mountpoint -q "$STORAGE"; then
  install -d -m 0750 -o nvr-core -g nvr-core "$STORAGE/rec" "$STORAGE/ev" "$STORAGE/faces"   # enregistrements, images/clips d'événements, vignettes de visages
  [ -f "$STORAGE/.nvr-volume" ] || { date -u +%FT%TZ > "$STORAGE/.nvr-volume"; chmod 0644 "$STORAGE/.nvr-volume"; }
  chgrp nvr-stream "$STORAGE/rec" "$STORAGE/ev" "$STORAGE/faces"; chmod 0750 "$STORAGE/rec" "$STORAGE/ev" "$STORAGE/faces"   # Nginx (groupe nvr-stream) peut les servir
else
  warn "$STORAGE n'est PAS un point de montage : aucun témoin créé, l'enregistrement restera désactivé."
fi

# --- Services -------------------------------------------------------------------------
log "Services systemd"
[ ! -f /etc/nvr/runtime.json ] || chgrp nvr-secrets /etc/nvr/runtime.json   # lisible par nvr-core (sous-réseaux autorisés)
printf 'NVR_STORAGE_ROOT=%s\nNVR_REQUIRE_MOUNT=%s\nNVR_DB=mysql:socket=/run/mysqld/mysqld.sock,user=nvr-core,db=nvr\nNVR_RTSP_PORT=8554\nNVR_FACE_MODELS=/opt/nvr/models\n' "$STORAGE" "$REQUIRE_MOUNT" > /etc/nvr/core.env; chown root:nvr-core /etc/nvr/core.env; chmod 0640 /etc/nvr/core.env
# Config go2rtc régénérée à chaque installation : aucun secret dedans (les flux caméras sont créés à chaud par nvr-core via le
# socket Unix) et passée EN LIGNE à go2rtc par un lanceur, pour qu'il ne puisse jamais écrire d'identifiants dans un fichier.
install -d -m 0755 /usr/local/lib/nvr
cat > /usr/local/lib/nvr/go2rtc-run <<'RUN'
#!/bin/sh
exec /usr/local/bin/go2rtc -config "$(cat /var/lib/nvr/go2rtc/go2rtc.json)"
RUN
chmod 0755 /usr/local/lib/nvr/go2rtc-run
/opt/nvr/venv/bin/python -m nvr_core --init-go2rtc /var/lib/nvr/go2rtc/go2rtc.json.new
chown nvr-core:nvr-stream /var/lib/nvr/go2rtc /var/lib/nvr/go2rtc/go2rtc.json.new
chmod 0750 /var/lib/nvr/go2rtc; chmod 0640 /var/lib/nvr/go2rtc/go2rtc.json.new
GO2RTC_CHANGED=0
cmp -s /var/lib/nvr/go2rtc/go2rtc.json.new /var/lib/nvr/go2rtc/go2rtc.json 2>/dev/null || GO2RTC_CHANGED=1
mv /var/lib/nvr/go2rtc/go2rtc.json.new /var/lib/nvr/go2rtc/go2rtc.json
rm -f /var/lib/nvr/go2rtc/go2rtc.yaml   # ancien format
# Le script de mise à jour est installé HORS du dépôt (propriété de root, 0755) : ni le panneau ni un dépôt modifié ne peuvent le remplacer entre deux mises à jour.
install -d -m 0755 -o root -g root /usr/local/lib/nvr
install -m 0755 -o root -g root "$SRC/deploy/nvr-update" /usr/local/lib/nvr/nvr-update.new && mv -f /usr/local/lib/nvr/nvr-update.new /usr/local/lib/nvr/nvr-update
ln -sfn /usr/local/lib/nvr/nvr-update /usr/local/sbin/nvr-update
for f in "$SRC"/deploy/systemd/*; do install -m 0644 "$f" /etc/systemd/system/; done
systemctl daemon-reload
systemctl enable --now go2rtc nvr-core nvr-queue nvr-notifier nvr-scheduler.timer nvr-apply.path >/dev/null
# Copie hors site : export nocturne de la base et de la configuration (l'envoi chiffré est fait par nvr-core, réglé dans le panneau : Sauvegarde).
systemctl enable --now nvr-dump.timer >/dev/null
# Mises à jour depuis le panneau : surveillance des demandes + recherche quotidienne d'une version plus récente (ne modifie rien).
systemctl enable --now nvr-update.path nvr-update-check.timer >/dev/null
systemctl start --no-block nvr-update-check.service >/dev/null 2>&1 || true
# Ancienne méthode (restic) : retirée. Nettoyage idempotent des unités et des dossiers d'une installation précédente.
for u in nvr-backup.timer nvr-backup-check.timer nvr-backup-restore.timer nvr-backup-verify.timer nvr-backup-req.path; do systemctl disable --now "$u" >/dev/null 2>&1 || true; done
rm -f /etc/systemd/system/nvr-backup*.timer /etc/systemd/system/nvr-backup*.path /etc/systemd/system/nvr-backup@.service; systemctl daemon-reload
# Référence initiale du journal d'intégrité : inscrit les fichiers déjà présents (idempotent ; en arrière-plan, priorité minimale, pas de blocage de l'installation).
if [ -f /etc/nvr/secrets/integrity.key ] && ! systemctl is-active --quiet nvr-integrity-baseline 2>/dev/null; then
  systemd-run --quiet --unit=nvr-integrity-baseline --uid=nvr-core --gid=nvr-core -p SupplementaryGroups="nvr-secrets nvr-stream" -p Nice=15 -p IOSchedulingClass=idle \
    -E NVR_DB="mysql:socket=/run/mysqld/mysqld.sock,user=nvr-core,db=nvr" -E NVR_STORAGE_ROOT="$STORAGE" \
    /opt/nvr/venv/bin/python -c 'import os; from nvr_core import integrity as i; from nvr_core.db import Db; k=i.load_key("/etc/nvr/secrets/integrity.key"); n=i.Integrity(Db(os.environ["NVR_DB"]), os.environ["NVR_STORAGE_ROOT"], k).baseline() if k else 0; print("référence initiale :", n, "fichiers")' >/dev/null 2>&1 || true
fi
[ "$GO2RTC_CHANGED" = 0 ] || systemctl restart go2rtc
# Le code Python/PHP vient d'être mis à jour : les services déjà lancés gardent l'ancien en mémoire, on les relance.
systemctl restart nvr-core nvr-queue nvr-notifier

# --- Pare-feu, fail2ban -----------------------------------------------------------------
log "nftables / fail2ban"
install -m 0644 "$SRC/deploy/nftables/nvr.nft" /etc/nftables.conf
nft -c -f /etc/nftables.conf
systemctl enable --now nftables >/dev/null; systemctl reload nftables || nft -f /etc/nftables.conf
install -m 0644 "$SRC/deploy/fail2ban/nvr-auth.conf" /etc/fail2ban/filter.d/nvr-auth.conf
install -m 0644 "$SRC/deploy/fail2ban/nvr.local" /etc/fail2ban/jail.d/nvr.local
# Proxys de confiance déjà configurés (assistant) : jamais bannis (leur adresse est celle de tous les visiteurs externes). Sinon, seulement le bouclage.
PROXIES="$(python3 -c "import json;print(' '.join(json.load(open('/etc/nvr/runtime.json')).get('trusted_proxies',[])))" 2>/dev/null || true)"
sed "s#@PROXIES@#$PROXIES#" "$SRC/deploy/fail2ban/ignoreip.conf.tpl" > /etc/fail2ban/jail.d/nvr-ignoreip.local
chmod 0644 /etc/fail2ban/jail.d/nvr-ignoreip.local
fail2ban-client -t >/dev/null 2>&1 || die "configuration fail2ban invalide"
systemctl enable fail2ban >/dev/null; systemctl restart fail2ban

# --- Jeton d'installation (seulement si l'assistant n'est pas terminé) ----------------------
TOKEN=/var/lib/nvr/setup/setup.token
rm -f /var/lib/nvr/setup.token   # ancien emplacement (dossier non inscriptible par nvr-web)
if [ "$(mariadb -N -e "SELECT value FROM nvr.settings WHERE \`key\`='setup_done'" 2>/dev/null || true)" != 1 ]; then
  if [ ! -s "$TOKEN" ] || [ -z "$(tr -d '0\n' < "$TOKEN")" ]; then
    (umask 077; openssl rand -hex 24 > "$TOKEN")
    chown nvr-web:nvr-web "$TOKEN"; chmod 0600 "$TOKEN"
  fi
  printf '\n  Assistant d'"'"'installation : https://<domaine ou IP>/installation\n  Jeton (usage unique) : %s\n\n' "$(cat "$TOKEN")"
else
  rm -f "$TOKEN"
  log "Installation déjà terminée : aucun jeton généré."
fi
log "Terminé."
