# Phase 0 — squelette, installation, socle de sécurité

## Contenu
Laravel 13 + assistant d'installation protégé par jeton à usage unique ; chiffrement AES-256-GCM (kid, AAD, rotation, refus du clair) ;
`nvr-core` (socket de santé, garde-fou de volume, rendu go2rtc validé) ; assistant root `nvr-apply` ; Nginx (HTTPS interne derrière NPM, `auth_request`,
liste blanche go2rtc) ; unités systemd durcies ; nftables ; `install.sh` ; fausse caméra RTSP.

## Exécuté et vert dans l'environnement de développement (Ubuntu 24.04, pas Debian 13)
- Pest : 24 tests (chiffrement, réseaux, assistant, jeton, throttle). pytest : 35 tests + 1 d'intégration (vrai go2rtc v1.11.0 + fausse caméra FFmpeg : image 1280×720 décodée par socket Unix ; `/api/config` et `/api/exit` refusés).
- `shellcheck install.sh`, `nft -c` sur le pare-feu, `nginx -t` (version 1.24, `http2 on` retiré pour ce contrôle seul).
- Nginx + PHP-FPM + go2rtc réels, en essai manuel (non automatisé) : 80→301 ; `/_s/ws` sans session 403 ; `src` invalide 404 ; `/_s/api/*` 404 ; `/_auth/stream` et `/_v/` 404 depuis l'extérieur ;
  avec auth simulée OK, la WebSocket traverse Nginx jusqu'à go2rtc (101). Cet essai a révélé un bug (sous-requête d'auth en POST → 500), corrigé.

## NON exécuté (à ne pas considérer comme fonctionnel)
- `install.sh` de bout en bout sur **Debian 13** (paquets, MariaDB `unix_socket`, PHP 8.4, services systemd, droits des fichiers/sockets, `nvr-apply.path`).
- Démarrage réel des unités systemd durcies (`MemoryDenyWriteExecute`, `SystemCallFilter` : go2rtc/Go peut exiger d'en relâcher certains).
- Appartenance `www-data` au groupe `nvr-stream` et droits du socket go2rtc (UMask 0007) ; nftables appliqué sur la VM ; fail2ban (aucune jail encore définie).
- Intégration avec Nginx Proxy Manager (WebSockets activés, `set_real_ip_from`).

## Recette à faire sur la VM
1. `sudo NVR_REF=claude/inspiring-cerf-nyui6c ./install.sh` sur une Debian 13 propre, puis une 2ᵉ fois (doit passer sans rien casser).
2. `systemctl status go2rtc nvr-core nvr-queue nginx php8.4-fpm mariadb` ; `curl -k https://localhost/healthz`.
3. Ouvrir l'assistant via NPM (Websockets activés), saisir le jeton, terminer ; vérifier que `/installation` renvoie 404 et que `/etc/nginx/nvr-trusted-proxies.conf` est rempli.
4. `ss -tlnp` : MariaDB et go2rtc non joignables hors loopback/socket ; 8555 écoute ; depuis Internet : 8555 injoignable.
5. `mountpoint /mnt/nvr` et présence de `/mnt/nvr/.nvr-volume`.
