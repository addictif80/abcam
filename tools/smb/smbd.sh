#!/usr/bin/env bash
# Serveur Samba (SMB) d'ESSAI, local, sans privilèges réseau : utilisateur « nvrtest » / « Test-Passw0rd », partages « sauvegardes » et « autre » (+ « prive », masqué).
# Usage : tools/smb/smbd.sh start <dossier> [port]   |   tools/smb/smbd.sh stop <dossier>   (root requis : création d'un utilisateur système de test)
set -euo pipefail
cmd="${1:?start|stop}"; D="$(readlink -m "${2:?dossier}")"; PORT="${3:-4455}"
case "$cmd" in
  start)
    pkill -f samba-dcerpcd 2>/dev/null || true; pkill -f 'rpcd_' 2>/dev/null || true; sleep 0.3      # auxiliaires d'un ancien essai : ils feraient attendre l'énumération des partages
    mkdir -p "$D"/{share1,share2,priv,lock,state,cache,pid} /run/samba/ncalrpc /var/lib/samba/private
    id nvrtest >/dev/null 2>&1 || useradd -M -s /usr/sbin/nologin nvrtest
    cat > "$D/smb.conf" <<CONF
[global]
   workgroup = WORKGROUP
   server role = standalone server
   interfaces = 127.0.0.1
   bind interfaces only = yes
   smb ports = $PORT
   log file = $D/log.%m
   private dir = $D/priv
   lock directory = $D/lock
   state directory = $D/state
   cache directory = $D/cache
   pid directory = $D/pid
   passdb backend = tdbsam:$D/priv/passdb.tdb
   map to guest = never
   disable spoolss = yes
   load printers = no
   printing = bsd
   printcap name = /dev/null
[sauvegardes]
   path = $D/share1
   read only = no
   valid users = nvrtest
   create mask = 0660
[autre]
   path = $D/share2
   read only = no
   valid users = nvrtest
[prive]
   path = $D/priv
   browseable = no
   valid users = root
CONF
    (echo 'Test-Passw0rd'; echo 'Test-Passw0rd') | smbpasswd -c "$D/smb.conf" -a -s nvrtest >/dev/null
    chown -R nvrtest "$D/share1" "$D/share2"
    # L'utilisateur de test doit pouvoir TRAVERSER les dossiers parents (les dossiers temporaires de pytest sont en 0700).
    p="$D"; while [ "$p" != "/" ]; do chmod a+x "$p" 2>/dev/null || true; p="$(dirname "$p")"; done
    (setsid smbd -s "$D/smb.conf" --foreground --no-process-group >"$D/smbd.out" 2>&1 &)
    for _ in $(seq 50); do (exec 3<>"/dev/tcp/127.0.0.1/$PORT") 2>/dev/null && break; sleep 0.2; done
    echo "ok $PORT" ;;
  stop) pkill -f "smbd -s $D/smb.conf" 2>/dev/null || true; pkill -f "configfile=$D/smb.conf" 2>/dev/null || true ;;
esac
