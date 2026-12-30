# Sécurité

Ce document décrit le modèle de menaces du NVR, ce qui le protège, ce que vous devez faire de votre côté, et comment signaler une faille.
Le détail de la dernière revue (méthode, résultats, ce qui n'a PAS pu être vérifié) est dans [docs/REVUE_SECURITE.md](docs/REVUE_SECURITE.md).

## Signaler une vulnérabilité

Ne publiez pas la faille dans un ticket public. Écrivez en privé au propriétaire du dépôt (GitHub : onglet *Security → Report a vulnerability* du dépôt, ou message direct).
Indiquez la version (`/admin/mises-a-jour`), les étapes pour reproduire et l'impact. Les secrets éventuellement exposés par la faille (clé 1min.ai, mot de passe SMTP, clé NVRK, mot de passe d'une caméra)
doivent être **changés immédiatement**, sans attendre la correction.

## Ce que le NVR protège (actifs)

| Actif | Pourquoi c'est sensible |
|---|---|
| Images et vidéos des caméras (direct, enregistrements, événements) | vie privée de la famille, des visiteurs, des voisins |
| Identifiants des caméras | donnent le contrôle direct des caméras |
| Comptes (annuaire LDAP, compte local de secours) et sessions | accès à tout ce qui précède |
| Empreintes de visages (si la reconnaissance est activée) | données biométriques (RGPD art. 9) |
| Clé de chiffrement des secrets et des sauvegardes hors site | sans elle les sauvegardes sont illisibles ; avec elle, elles sont lisibles |

## Menaces prises en compte et parades

| Menace | Parade en place |
|---|---|
| Accès au direct ou aux fichiers sans droit | Nginx `auth_request` sur **chaque** flux et fichier ; vidéos hors du webroot, servies par `X-Accel-Redirect` ; droits par caméra revérifiés côté serveur ; sources go2rtc limitées à des URL RTSP construites par l'application ; en-têtes d'identification forgés ignorés (testé) |
| Accès à l'API go2rtc | écoute uniquement sur un socket Unix ; seul le port média WebRTC 8555 est ouvert (pare-feu) ; liste blanche des chemins ; aucun serveur STUN public |
| Vol de mot de passe, force brute | LDAPS/StartTLS vérifié, compte de service en lecture seule ; limitation de débit par adresse et par compte ; verrouillage temporaire ; fail2ban (accès directs) ; 2FA e-mail ou TOTP ; codes à usage unique, hachés |
| Vol de session, de cookie, de jeton | cookies `HttpOnly`, `Secure`, `SameSite=Lax` ; connexion persistante par sélecteur + validateur haché avec rotation ; appareils révocables ; sessions coupées en moins de 5 minutes après retrait de droits dans l'annuaire |
| CSRF, XSS, injection | jeton CSRF + contrôle `Sec-Fetch-Site` (testé : site étranger refusé) ; CSP stricte sans script en ligne ; échappement systématique ; requêtes SQL paramétrées ; texte renvoyé par une IA ou lu dans une image traité comme donnée |
| Compromission du processus web | `nvr-web` n'a aucun droit root ; services systemd durcis (un utilisateur par service, système de fichiers en lecture seule, appels système filtrés) ; mises à jour par un service dédié aux commandes fixes |
| Compromission de go2rtc (flux caméras non fiables) | utilisateur dédié, `IPAddressDeny` (réseaux privés et Tailscale seulement), aucune capacité, `/mnt/nvr` et les secrets inaccessibles |
| Vol du disque ou de la base | identifiants des caméras et secrets chiffrés (AES-256-GCM), clé **hors base** ; sauvegarde hors site chiffrée avant l'envoi |
| Falsification des enregistrements ou du journal | journal d'intégrité signé (chaîne HMAC), ancre envoyée hors site, vérification périodique |
| Mise à jour malveillante ou défaillante | versions **taguées** uniquement, dépôt propre exigé, sauvegarde de la base, test de santé, **retour arrière automatique** ; dépendances Python figées avec empreintes SHA-256 |
| Données envoyées à un tiers | IA désactivée par défaut ; **modèle local disponible (rien ne sort, fichiers vérifiés par SHA-256)** ; avec 1min.ai : activation par caméra avec avertissement et reconnaissance obligatoire, masques appliqués avant l'envoi, journal des envois (jamais le contenu) |

## Hors périmètre (à votre charge)

- **Réseau des caméras** : mettez-les sur un réseau isolé (VLAN), sans accès à Internet, joignable seulement par le NVR. Les caméras grand public reçoivent peu de correctifs.
  Le NVR ne peut pas protéger une caméra qui parle à Internet.
- **Machine hôte** : accès SSH par clé seulement, mises à jour Debian régulières (`unattended-upgrades` recommandé), hyperviseur protégé.
- **Proxy inverse** (Nginx Proxy Manager) : si le panneau est exposé à Internet, c'est lui qui voit l'adresse réelle du visiteur ; configurez ses propres limites et son certificat. fail2ban sur la VM ne
  protège que les accès directs (réseau local, Tailscale) : derrière un proxy, l'adresse bloquée serait celle du proxy, donc elle est **exemptée** (liste des proxys de confiance de l'assistant).
- **Clé NVRK** (sauvegarde hors site) : à conserver **hors de la machine** ; elle n'est affichée qu'une fois.
- **Port 8555** (WebRTC) : ouvert seulement aux réseaux privés et Tailscale ; ne le redirigez jamais depuis Internet sans y réfléchir (le panneau se replie sur MSE en 443 s'il n'est pas joignable).

## Bonnes pratiques d'exploitation

1. Gardez `APP_DEBUG=false` (réglé par l'installation) et ne copiez jamais `/etc/nvr` dans Git, un ticket ou une conversation.
2. Mettez à jour depuis **Administration → Mises à jour** (versions taguées) ; lisez les notes de version.
3. Après un départ d'un membre de la famille : retirez-le du groupe `nvr_*` de l'annuaire (coupure en moins de 5 minutes) et révoquez ses appareils (Utilisateurs).
4. Surveillez le **journal d'audit** (échecs de connexion, flux refusés, exports, verrouillages, changements de réglages).
5. Testez la **restauration** (docs/SAUVEGARDE.md) au moins une fois : une sauvegarde jamais restaurée n'est pas une sauvegarde.
6. Si un secret a fuité : changez-le à la source (mot de passe de la caméra, clé 1min.ai, mot de passe SMTP, mot de passe SMB), puis dans le panneau.

## Versions prises en charge

Seule la dernière version taguée reçoit des correctifs de sécurité.
