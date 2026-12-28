#!/usr/bin/env bash
# Désinstallation du NVR. PRUDENTE par défaut : arrête et retire les services, la configuration web, le pare-feu et fail2ban du NVR, mais CONSERVE
# les enregistrements (/mnt/nvr), la base de données, les clés de chiffrement et la configuration (/etc/nvr) : une réinstallation retrouve tout.
#
#   ./uninstall.sh                    # retire les services (aucune donnée supprimée) ; demande une confirmation
#   ./uninstall.sh --dry-run          # affiche ce qui serait fait, ne modifie rien
#   ./uninstall.sh --delete-database  # supprime AUSSI la base « nvr » et ses utilisateurs (réglages, événements, comptes locaux)
#   ./uninstall.sh --delete-config    # supprime AUSSI /etc/nvr (clés de chiffrement : les sauvegardes hors site deviennent ILLISIBLES sans votre copie de la clé NVRK)
#   ./uninstall.sh --delete-recordings# supprime AUSSI le contenu de /mnt/nvr (enregistrements, images, clips) ; le point de montage n'est jamais touché
#   ./uninstall.sh --delete-all       # les trois ci-dessus + le code (/opt/nvr) et les utilisateurs système
# Chaque suppression de données demande de taper un mot précis. Les paquets Debian (nginx, mariadb, php…) ne sont PAS désinstallés : d'autres usages sont possibles.
set -euo pipefail

log()  { printf '\033[1;34m[nvr]\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33m[nvr] ATTENTION :\033[0m %s\n' "$*" >&2; }
die()  { printf '\033[1;31m[nvr] ERREUR :\033[0m %s\n' "$*" >&2; exit 1; }

DRY=0; DEL_DB=0; DEL_CFG=0; DEL_REC=0; DEL_CODE=0; ASSUME=0
for a in "$@"; do
  case "$a" in
    --dry-run) DRY=1 ;;
    --delete-database) DEL_DB=1 ;;
    --delete-config) DEL_CFG=1 ;;
    --delete-recordings) DEL_REC=1 ;;
    --delete-all) DEL_DB=1; DEL_CFG=1; DEL_REC=1; DEL_CODE=1 ;;
    --yes-i-know) ASSUME=1 ;;       # réservé aux essais automatisés : ne saute JAMAIS les mots de confirmation des suppressions de données
    -h|--help) sed -n 2,14p "$0"; exit 0 ;;
    *) die "option inconnue : $a" ;;
  esac
done
[ "$(id -u)" = 0 ] || die "à lancer en root"

ROOT="${NVR_ROOT:-}"                      # préfixe de test (jamais utilisé en production)
STORAGE="${NVR_STORAGE:-/mnt/nvr}"
SERVICES="nvr-update.path nvr-update-check.timer nvr-update-check.service nvr-update.service nvr-dump.timer nvr-dump.service nvr-scheduler.timer nvr-scheduler.service nvr-apply.path nvr-apply.service nvr-notifier.service nvr-queue.service nvr-core.service go2rtc.service"
UNITS="go2rtc.service nvr-apply.path nvr-apply.service nvr-core.service nvr-dump.service nvr-dump.timer nvr-notifier.service nvr-queue.service nvr-scheduler.service nvr-scheduler.timer nvr-update-check.service nvr-update-check.timer nvr-update.path nvr-update.service"

run() { if [ "$DRY" = 1 ]; then printf '   (simulation) %s\n' "$*"; else "$@"; fi; }
confirm() {          # confirm "MOT" "explication" : exige que la personne tape le mot ; jamais contourné par --yes-i-know pour les données
  local word="$1"; shift
  [ "$DRY" = 1 ] && { printf '   (simulation) confirmation « %s » : %s\n' "$word" "$*"; return 0; }
  printf '\033[1;33m%s\033[0m\nTapez %s pour confirmer (autre chose = annuler) : ' "$*" "$word"
  local r; read -r r || r=""
  [ "$r" = "$word" ] || { warn "annulé : $word non saisi"; return 1; }
}

log "Désinstallation du NVR$([ "$DRY" = 1 ] && echo ' (SIMULATION : rien ne change)')"
echo "  - Services arrêtés et retirés, configuration Nginx / PHP-FPM / fail2ban / pare-feu du NVR retirée."
echo "  - Conservés : $STORAGE (enregistrements), la base de données, /etc/nvr (clés), le code /opt/nvr$([ "$DEL_DB$DEL_CFG$DEL_REC$DEL_CODE" != 0000 ] && echo '  —  SAUF ce qui est demandé ci-dessous')."
[ "$DEL_DB" = 1 ]  && echo "  - SUPPRIMÉ : la base de données « nvr » et ses utilisateurs."
[ "$DEL_CFG" = 1 ] && echo "  - SUPPRIMÉ : /etc/nvr, dont les CLÉS de chiffrement."
[ "$DEL_REC" = 1 ] && echo "  - SUPPRIMÉ : le contenu de $STORAGE (enregistrements, événements, exports)."
[ "$DEL_CODE" = 1 ] && echo "  - SUPPRIMÉ : /opt/nvr (code, environnement Python) et les utilisateurs système nvr-*."
if [ "$ASSUME" != 1 ] && [ "$DRY" != 1 ]; then
  printf 'Continuer ? (oui/non) : '; read -r r || r=""; [ "$r" = oui ] || die "annulé"
fi

# 1) Services
log "Arrêt des services"
for s in $SERVICES; do run systemctl disable --now "$s" >/dev/null 2>&1 || true; done
for u in $UNITS; do run rm -f "$ROOT/etc/systemd/system/$u"; done
run rm -rf "$ROOT/etc/systemd/system/nvr-core.service.d" 2>/dev/null || true
run systemctl daemon-reload || warn "systemctl daemon-reload impossible (systemd absent ?)"

# 2) Web
log "Nginx et PHP-FPM"
run rm -f "$ROOT/etc/nginx/conf.d/nvr.conf" "$ROOT/etc/nginx/nvr-trusted-proxies.conf"
run rm -f "$ROOT"/etc/php/*/fpm/pool.d/nvr.conf
if [ "$DRY" != 1 ] && command -v nginx >/dev/null 2>&1; then nginx -t >/dev/null 2>&1 && systemctl reload nginx || warn "Nginx : vérifiez sa configuration (nginx -t) ; le TLS interne du NVR est à retirer à la main si besoin"; fi
if [ "$DRY" != 1 ]; then
  for f in /etc/php/*/fpm/php-fpm.conf; do [ -e "$f" ] || continue; v="$(echo "$f" | cut -d/ -f4)"; systemctl reload "php$v-fpm" 2>/dev/null || true; done
fi

# 3) Pare-feu et fail2ban : le pare-feu du NVR est retiré (la table « nvr » seulement) ; l'ancien fichier est gardé à côté
log "Pare-feu et fail2ban"
if command -v nft >/dev/null 2>&1; then run nft delete table inet nvr 2>/dev/null || true; fi
if [ -f "$ROOT/etc/nftables.conf" ] && grep -q "table inet nvr" "$ROOT/etc/nftables.conf" 2>/dev/null; then
  run mv "$ROOT/etc/nftables.conf" "$ROOT/etc/nftables.conf.nvr-retire"
  warn "le pare-feu du NVR est retiré : cette machine n'est PLUS filtrée par nftables. Mettez en place votre propre filtrage si elle reste accessible."
fi
run rm -f "$ROOT/etc/fail2ban/filter.d/nvr-auth.conf" "$ROOT/etc/fail2ban/jail.d/nvr.local" "$ROOT/etc/fail2ban/jail.d/nvr-ignoreip.local"
[ "$DRY" = 1 ] || systemctl restart fail2ban 2>/dev/null || true

# 4) Fichiers d'exécution et de service
log "Fichiers de service"
run rm -rf "$ROOT/usr/local/lib/nvr" "$ROOT/run/nvr" "$ROOT/run/nvr-core" "$ROOT/var/lib/nvr/pending"
run rm -f "$ROOT/usr/local/bin/nvr-admin"

# 5) Données (suppressions confirmées une à une)
if [ "$DEL_DB" = 1 ]; then
  if confirm "SUPPRIMER-BASE" "La base de données « nvr » (comptes locaux, caméras, événements, réglages) va être supprimée définitivement."; then
    run mariadb -e "DROP DATABASE IF EXISTS nvr; DROP USER IF EXISTS 'nvr-web'@'localhost'; DROP USER IF EXISTS 'nvr-core'@'localhost'; DROP USER IF EXISTS 'nvr-dump'@'localhost';"
  fi
fi
if [ "$DEL_REC" = 1 ]; then
  if confirm "SUPPRIMER-ENREGISTREMENTS" "Le contenu de $STORAGE va être supprimé (le dossier et son point de montage restent)."; then
    if [ "$DRY" != 1 ] && ! mountpoint -q "$STORAGE"; then die "$STORAGE n'est pas un point de montage : refus de supprimer (protège le disque système)"; fi
    for d in rec ev faces ex; do run rm -rf "${STORAGE:?}/$d"; done
  fi
fi
if [ "$DEL_CFG" = 1 ]; then
  if confirm "SUPPRIMER-CLES" "/etc/nvr va être supprimé, avec les clés de chiffrement. Les sauvegardes hors site chiffrées ne seront lisibles qu'avec votre copie de la clé NVRK."; then
    run rm -rf "$ROOT/etc/nvr"
  fi
fi
if [ "$DEL_CODE" = 1 ]; then
  run rm -rf "$ROOT/opt/nvr" "$ROOT/var/lib/nvr" "$ROOT/var/log/nvr"
  for u in nvr-web nvr-core nvr-go2rtc nvr-dump; do run userdel "$u" 2>/dev/null || true; done
  for g in nvr-secrets nvr-stream; do run groupdel "$g" 2>/dev/null || true; done
fi

log "Terminé$([ "$DRY" = 1 ] && echo ' (simulation)')."
[ "$DEL_DB$DEL_CFG$DEL_REC$DEL_CODE" = 0000 ] && echo "Rien n'a été supprimé côté données : relancez ./install.sh pour retrouver l'installation telle quelle."
exit 0
