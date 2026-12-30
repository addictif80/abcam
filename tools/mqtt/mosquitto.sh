#!/usr/bin/env bash
# Courtier MQTT (Mosquitto) d'ESSAI, local : écoute sur 127.0.0.1 seulement, sans toucher à la configuration du système.
#   tools/mqtt/mosquitto.sh start <dossier> [port] [mode]   |   tools/mqtt/mosquitto.sh stop <dossier>
# Utilisateurs : « ha » / « Ha-Passw0rd » (lecture/écriture de tout) ; « nvr » / « Nvr-Passw0rd » (limité à abcam/# et homeassistant/#, comme le conseille docs/HOME_ASSISTANT.md).
# mode : « plain » (défaut, port nu) · « tls » (TLS avec un certificat auto-signé : $D/ca.pem à fournir au client, nom « localhost »).
# Aucune connexion anonyme. Aucun service système n'est démarré : un processus mosquitto, arrêté par « stop ».
set -euo pipefail
cmd="${1:?start|stop}"; D="$(readlink -m "${2:?dossier}")"; PORT="${3:-18830}"; MODE="${4:-plain}"
case "$cmd" in
  start)
    mkdir -p "$D"
    : > "$D/passwd"
    mosquitto_passwd -b -c "$D/passwd" ha 'Ha-Passw0rd' >/dev/null 2>&1
    mosquitto_passwd -b "$D/passwd" nvr 'Nvr-Passw0rd' >/dev/null 2>&1
    cat > "$D/acl" <<'ACL'
user ha
topic readwrite #

user nvr
topic readwrite abcam/#
topic readwrite homeassistant/#
topic readwrite autre/#
ACL
    # le test « utilisateur restreint » : « nvr » ne peut PAS écrire hors de abcam/, homeassistant/ et autre/ (voir tests/test_mqttbridge.py)
    if [ "$MODE" = tls ]; then
      openssl req -x509 -newkey rsa:2048 -nodes -keyout "$D/key.pem" -out "$D/ca.pem" -days 2 -subj "/CN=localhost" -addext "subjectAltName=DNS:localhost,IP:127.0.0.1" >/dev/null 2>&1
      LISTEN="listener $PORT 127.0.0.1
certfile $D/ca.pem
keyfile $D/key.pem
tls_version tlsv1.2"
    else
      LISTEN="listener $PORT 127.0.0.1"
    fi
    cat > "$D/mosquitto.conf" <<CONF
$LISTEN
allow_anonymous false
password_file $D/passwd
acl_file $D/acl
persistence false
user root
log_dest file $D/log
log_type error
log_type warning
pid_file $D/pid
CONF
    chmod 0644 "$D/passwd" "$D/acl" 2>/dev/null || true
    (setsid mosquitto -c "$D/mosquitto.conf" >"$D/out" 2>&1 &)
    for _ in $(seq 1 50); do
      (exec 3<>"/dev/tcp/127.0.0.1/$PORT") 2>/dev/null && { echo "mosquitto prêt sur 127.0.0.1:$PORT ($MODE)"; exit 0; }
      sleep 0.1
    done
    echo "mosquitto n'a pas démarré :"; cat "$D/out" "$D/log" 2>/dev/null || true; exit 1
    ;;
  stop)
    [ -f "$D/pid" ] && kill "$(cat "$D/pid")" 2>/dev/null || true
    pkill -f "mosquitto -c $D/mosquitto.conf" 2>/dev/null || true
    ;;
  *) echo "usage : $0 start|stop <dossier> [port] [plain|tls]" >&2; exit 2 ;;
esac
