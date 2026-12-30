# Revue de sécurité

Revue faite par l'assistant de développement sur le dépôt, **avant l'essai de 72 h** et avant toute mise en production. Elle n'a **pas** été faite par un tiers indépendant.
Principe de lecture : chaque ligne dit si le point a été **exécuté** (test automatique ou manuel dans l'environnement de développement), **lu** (revue de code seulement) ou **non vérifiable ici**.

## Méthode

| Contrôle | Outil / test | Résultat |
|---|---|---|
| Matrice des droits sur **toutes** les routes (154) | `tests/Feature/SecurityMatrixTest.php` : routes publiques = liste relue ; anonyme refusé partout ; lecteur/utilisateur refusés sur toute route admin ; administrateur de l'annuaire refusé sur toute route super-admin ; session ancienne (cookie) refusée sur toute route super-admin | **exécuté, passe** |
| Accès à l'objet d'autrui (IDOR) | `tests/Feature/IdorTest.php` : exports, signets, dispositions, appareils, abonnements push, PTZ/positions/patrouilles/lumière, relecture/images/clips, listes et statistiques | **exécuté, passe** |
| XSS (données hostiles dans noms de caméras, utilisateurs, personnes, écrans, signets, descriptions IA, invitations…) | `tests/Feature/XssTest.php` sur 18 pages et 9 réponses JSON | **exécuté, passe** |
| Pile réelle (Nginx + PHP-FPM + go2rtc + nvr-core) | `tools/e2e/security_http.js` : en-têtes (HSTS, CSP stricte, nosniff, Referrer-Policy), ~25 chemins sensibles fermés, TRACE refusé, cookie de session, **autorisation des flux** (caméra non autorisée refusée sur WebSocket et WebRTC ; en-têtes d'identification forgés ignorés ; paramètres piégés), CSRF (site étranger, origine étrangère, sous-domaine voisin, sans jeton, faux jeton refusés ; bon jeton accepté), `Cache-Control: no-store` | **exécuté, passe** |
| Dépendances PHP | `composer audit` | 4 avis trouvés (dont 2 « high » sur `egulias/email-validator`, validation d'adresses / injection de commandes SMTP), **corrigés** par mise à jour (email-validator 4.0.7, commonmark 2.12.0, nette/utils 4.1.7) ; 0 avis restant |
| Dépendances JavaScript | `npm audit` (ui/) | 0 vulnérabilité |
| Dépendances Python | `pip-audit` sur le fichier figé | 0 vulnérabilité connue |
| Analyse statique Python | `bandit` (moyenne et plus) | 5 signalements examinés : 2 faux positifs (SHA-1/MD5 **imposés** par WS-Security et RTSP Digest, documentés), 3 requêtes SQL assemblées (listes de `?` seulement) **réécrites** avec liste blanche de colonnes, 1 TLS non vérifié d'essai **verrouillé** (jamais possible vers un autre hôte que la machine) |
| Analyse statique shell | `shellcheck` sur `install.sh`, `uninstall.sh`, scripts | 0 avertissement |
| Recherche de motifs dangereux (PHP : `exec`, `unserialize`, SQL brut, `{!! !!}` ; JS : `innerHTML`, `eval` ; Python : `shell=True`, `pickle`, `verify=False`) | recherche textuelle | aucun usage dangereux ; le seul `{!! !!}` est une constante du gabarit |
| Durcissement systemd | `systemd-analyze security --offline` | voir tableau ci-dessous |
| Pare-feu | `nft -c -f` (syntaxe) | **syntaxe valide** ; comportement réel **non vérifiable ici** (pas de noyau dédié) |
| Filtre fail2ban | `fail2ban-regex` sur des lignes types | **exécuté** : reconnaît les échecs d'authentification, ignore le reste ; prison réelle **non vérifiable ici** |

### Durcissement des services (score `systemd-analyze security`, plus bas = mieux)

| Unité | Avant | Après |
|---|---|---|
| go2rtc | 2,4 | **1,4** (+ aucun accès à Internet : `IPAddressDeny=any`, réseaux privés et Tailscale autorisés) |
| nvr-core | 2,5 | 2,5 |
| nvr-queue / nvr-notifier / nvr-scheduler | 6,5 | **1,5** |
| nvr-dump | 3,5 | 3,5 |
| nvr-apply (root) | 8,9 | **4,2** |
| nvr-update-check (root) | 8,9 | **2,4** |
| nvr-update (root, installe des paquets, redémarre les services) | 8,9 | **5,7** : ne peut pas être beaucoup plus fermé sans empêcher l'installation ; c'est pourquoi il n'exécute que des **commandes fixes** et refuse tout dépôt modifié localement |

## Constats et corrections

| # | Constat | Gravité | État |
|---|---|---|---|
| 1 | Dépendances PHP : `egulias/email-validator` ≤ 4.0.5 (injection de commandes SMTP par CRLF, consommation de CPU), `league/commonmark`, `nette/utils` | élevée / moyenne | **corrigé** (mise à jour) |
| 2 | Route Laravel `GET/PUT /storage/{path}` (service de fichiers du disque local) ouverte sans authentification | faible (aucun fichier n'y était sous une URL signée, mais surface inutile) | **corrigé** (`serve=false`, test de non-régression) |
| 3 | Route interne `/internal/auth/stream` joignable depuis l'extérieur (répondait 401) | faible (information) | **corrigé** (Nginx : `location ^~ /internal/ { return 404; }`) |
| 4 | go2rtc contactait un serveur STUN public par défaut | moyenne (fuite de l'adresse de la machine vers un tiers, dépendance à Internet) | **corrigé** (`ice_servers: []`, candidats annoncés explicitement, `IPAddressDeny`) ; test ajouté sur la configuration générée. L'absence réelle de requêtes STUN n'a pas été constatée par capture réseau (à vérifier : `ss -u -n state established` / `tcpdump` pendant une session WebRTC) ; `IPAddressDeny` l'empêche de toute façon |
| 5 | Unités PHP (queue, notifier, scheduler) peu durcies, avec une option déclarée deux fois | moyenne | **corrigé** (jeu complet d'options, score 6,5 → 1,5) |
| 6 | `nvr-apply`, `nvr-update`, `nvr-update-check` (root) peu confinés | moyenne | **corrigé en partie** (voir tableau ; `nvr-update` reste à 5,7 par nécessité) |
| 7 | fail2ban installé mais **aucune prison** ne lisait les échecs d'authentification du panneau | moyenne | **corrigé** : échecs écrits au journal système (`nvr-auth`, adresse + identifiant nettoyé, jamais de secret), filtre et prison fournis, proxys de confiance exemptés. **Limite** : derrière Nginx Proxy Manager, bannir l'adresse réelle sur cette VM ne sert à rien (les paquets viennent du proxy) ; la protection repose alors sur la limitation de débit et le verrouillage par compte, et un bannissement est à faire **dans le proxy** |
| 8 | Installation des dépendances Python « dernière version » à chaque installation | moyenne (chaîne d'approvisionnement) | **corrigé** : `core/requirements.lock` (versions figées + SHA-256, `pip --require-hashes`) ; `tools/update-locks.sh` pour les renouveler et auditer |
| 9 | Requêtes SQL assemblées par texte (liste d'identifiants, noms de colonnes) | faible (valeurs internes, non exploitable) | **corrigé** (marqueurs `?`, liste blanche) |
| 10 | Possibilité théorique de désactiver la vérification TLS vers 1min.ai via une variable d'environnement d'essai | faible | **corrigé** (impossible vers un autre hôte que la machine) |
| 11 | Journal d'audit jamais purgé | faible (RGPD : conservation illimitée) | **corrigé** : purge quotidienne au-delà de 365 jours (réglable, jamais moins de 30) |
| 12 | `X-Frame-Options` absent (la CSP `frame-ancestors none` protège déjà) | information | **corrigé** (ajouté en plus) |
| 13 | Désinstallation absente | — | **ajoutée** : `uninstall.sh` (prudent par défaut, confirmations écrites pour toute suppression de données ; simulation `--dry-run`) |

## Points relevés par rapport à familyboard

- Mises à jour : `git pull --ff-only` remplacé par un service root dédié aux commandes fixes, avec sauvegarde, santé et retour arrière (déjà livré).
- Push : abonnements et nettoyage repris ; images en option, URL signées courtes.
- IA : le corps des erreurs du fournisseur n'est jamais répercuté ; réponse validée strictement ; clé chiffrée, jamais réaffichée.
- Comptes : connexion **par bind LDAP** (familyboard : connexion locale, LDAP pour le provisionnement) ; jetons stockés hachés ; adresse e-mail des invitations vérifiée côté annuaire.

## Ce que cette revue n'a PAS pu vérifier (à faire ou à accepter)

1. **Rien n'a été exécuté contre vos vraies caméras, votre vrai LDAP, votre vrai SMTP, 1min.ai, vos téléphones** : seulement des simulations (caméras RTSP/ONVIF factices, OpenLDAP et Samba locaux, serveur SMTP factice).
2. **Le pare-feu nftables et fail2ban réels** (noyau, journald) : syntaxe et expressions vérifiées, comportement à confirmer sur la VM (`nft list ruleset`, `fail2ban-client status nvr-auth`).
3. **Le durcissement systemd** a été évalué hors ligne (`--offline`) ; **un démarrage réel de chaque unité sur Debian** reste à constater (`systemctl status`, `journalctl -u …`) : une option trop stricte peut empêcher un démarrage. Les unités modifiées dans cette revue sont : go2rtc, nvr-queue, nvr-notifier, nvr-scheduler, nvr-apply, nvr-update, nvr-update-check.
4. **Test d'intrusion** réel (fuzzing, scanners web, contournement de proxy) : non fait.
5. **Essai de 72 h** (coupures réseau, redémarrage, disque plein) : procédure dans `docs/ESSAI_72H.md`, **à exécuter par vous sur la VM** ; non réalisé.
6. **Conformité juridique** : voir `docs/RGPD.md`, ce n'est pas un avis juridique.
7. **Caméras** : leur micrologiciel et leur exposition à Internet relèvent de vous (réseau isolé).

## Ajout postérieur à la revue : IA locale

Le fournisseur d'IA local (`docs/IA_LOCALE.md`) a été ajouté après la revue ci-dessus. Points de sécurité vérifiés par test : fichiers du modèle **jamais chargés** s'ils sont absents ou altérés (somme SHA-256, même pour un octet), nom de modèle validé par liste fermée (jamais un chemin), OpenCV importé à la demande et sondé dans un processus à part (un OpenCV cassé ne fait pas tomber `nvr-core`), **aucune connexion réseau pendant l'analyse** (test qui l'interdit), 0 octet « envoyé » dans le journal, réponse produite au même format strict que le fournisseur tiers (`parse_analysis`), image illisible → erreur normalisée (jamais d'événement bloqué « en attente »), bascule vers 1min.ai **sans envoi** tant que la reconnaissance n'est pas donnée caméra par caméra. Le téléchargement du modèle à l'installation passe par `github.com` (versions figées, somme vérifiée) ; `bandit` (aucun signalement nouveau : seul reste le B323 déjà traité, TLS d'essai verrouillé) et `pip-audit` (0 vulnérabilité) ont été relancés ; aucune dépendance n'a été ajoutée.
