# abcam — NVR auto-hébergé

Enregistreur vidéo réseau pour caméras IP (testé avec des TP-Link Tapo PTZ), **sans Docker** : paquets Debian, binaires à version figée et vérifiée, services systemd, un utilisateur système par service.
Interface en **français**, pensée pour le téléphone d'abord (PWA installable). Direct en WebRTC (repli MSE), enregistrement, relecture, événements, notifications, comptes via LDAP.

> État : développé et testé avec de **fausses caméras** et des serveurs simulés (LDAP, SMTP, SMB, 1min.ai). **Aucune validation sur vos vraies caméras, votre annuaire, vos téléphones ni en 72 h** :
> voir « Ce qu'il vous reste à tester » et `docs/ESSAI_72H.md`.

## Prérequis

- Debian 13 (x86_64 ou arm64), une VM ou une machine dédiée, accès root ; disque d'enregistrement monté sur **`/mnt/nvr`** (sinon l'enregistrement reste désactivé, par sécurité).
- Caméras sur un réseau isolé joignable par la VM (RTSP 554, ONVIF 2020 pour les Tapo, « compte caméra » créé dans l'appli du fabricant).
- Un nom de domaine et un certificat valide pour l'accès extérieur (via votre proxy inverse, ou Let's Encrypt / Tailscale).

## Installation

```bash
git clone https://github.com/addictif80/abcam /root/abcam && cd /root/abcam
NVR_REF=<tag vX.Y.Z> ./install.sh      # en production : un tag ; « main » pour suivre le développement
```

`install.sh` est **idempotent** (rejouable sans risque : il ne remplace jamais une clé, un secret, la base ni un réglage). Il affiche à la fin le **jeton d'installation** : ouvrez ensuite
`https://<adresse de la VM>/installation` pour l'assistant (domaine, proxys de confiance, sous-réseaux de découverte, annuaire LDAP, e-mail, premier compte local de secours avec TOTP).

Variables utiles : `NVR_REQUIRE_MOUNT=0` (un seul disque, `/mnt/nvr` n'est qu'un dossier ; déconseillé), `NVR_REF`, `NVR_REPO_URL`.

## Exploitation courante

| Besoin | Où / comment |
|---|---|
| Mettre à jour | **Administration → Mises à jour** (versions taguées, sauvegarde de la base, test de santé, retour arrière automatique) ; voir `docs/MISES_A_JOUR.md` |
| Commandes Laravel | `nvr-admin <commande>` (jamais `php artisan` en root : les fichiers changeraient de propriétaire) |
| État des services | `systemctl status go2rtc nvr-core nvr-queue nvr-notifier nginx mariadb fail2ban` |
| Journaux | `journalctl -u nvr-core -u go2rtc -u nvr-queue -u nvr-notifier -e` ; journal d'audit dans le panneau |
| État de l'enregistrement | `curl --unix-socket /run/nvr-core/core.sock http://x/rec/status` ; `…/health` |
| Diagnostic d'une caméra | `/opt/nvr/venv/bin/python -m nvr_core.diag <IP> [--move] [--light]` (le mot de passe est demandé, jamais affiché) |
| Purger l'enregistré | **Caméras → Stockage** (purge ciblée ou totale) ; automatique : rétention 7 jours (réglable) |
| Sauvegarde hors site, restauration | `docs/SAUVEGARDE.md` |
| Son (direct, relecture), visages, invitations, écrans sans connexion, IA (locale ou 1min.ai), lumière | `docs/SON.md`, `docs/VISAGES.md`, `docs/INVITATIONS.md`, `docs/IA_LOCALE.md`, `docs/PHASE5.md`, `docs/LUMIERE.md` |
| Désinstaller | `./uninstall.sh --dry-run` puis `./uninstall.sh` (conserve les données) ; options `--delete-*` avec confirmation écrite |

## Documentation

- `docs/PLAN.md` — architecture, schéma, menaces, parcours, phases.
- `SECURITY.md` — modèle de menaces, ce qui est protégé, ce qui reste à votre charge, signalement.
- `docs/REVUE_SECURITE.md` — revue de sécurité : méthode, constats, corrections, ce qui n'a pas pu être vérifié.
- `docs/RGPD.md` — données traitées, durées, transfert vers 1min.ai, reconnaissance de visages, vos obligations.
- `docs/ESSAI_72H.md` — essai de 72 h avec pannes (coupures réseau, redémarrage, disque plein) : procédure et tableau à remplir.
- `docs/PHASE1.md … PHASE5.md`, `docs/DESIGN.md` — le détail par fonctionnalité.

## Tests

| Quoi | Commande | Remarque |
|---|---|---|
| Panneau (Pest) | `cd app && php artisan test` | base de données SQLite de test ; droits par rôle (matrice sur toutes les routes), IDOR, XSS |
| Cœur Python (pytest) | `cd core && pytest -q` | LDAP réel : `NVR_TEST_LDAP=1` avec `slapd` installé ; SMB réel : Samba local (`tools/smb/smbd.sh`) ; visages : `NVR_FACE_MODELS=<dossier des modèles>` |
| Pile complète, vrai navigateur | `E2E_SCRIPT=<script>.js bash tools/e2e/run.sh` | Nginx + PHP-FPM + go2rtc + nvr-core + fausses caméras RTSP/ONVIF (FFmpeg) ; scripts dans `tools/e2e/` (direct, auth, IA, hors site, écrans, mises à jour, visages, invitations, intégrité, **sécurité HTTP**) |
| Dépendances | `tools/update-locks.sh` | régénère les versions figées avec empreintes, puis `composer audit` et `pip-audit` |

## Ce qu'il vous reste à tester (je ne peux pas le faire à votre place)

1. **Vos vraies caméras** : découverte, flux principal/secondaire, PTZ (axes, positions, patrouilles), nuit/infrarouge, détection de mouvement et réglages de sensibilité.
2. **Votre annuaire LDAP (Synology)** : LDAPS/StartTLS avec certificat vérifié, groupes `nvr_admins` / `nvr_users` / `nvr_viewers`, coupure en moins de 5 minutes après retrait d'un groupe, invitation par e-mail.
3. **Votre SMTP** : envoi du code 2FA, des invitations et du message de test.
4. **Vos téléphones** : installation PWA (Android ; iOS : ajout à l'écran d'accueil), notifications, ouverture de la timeline au clic, direct en 4G/5G (WebRTC puis repli MSE), écrans sans connexion sur tablette/TV.
5. **IA** : le modèle local sur vos caméras (nuit, distance, faux positifs, charge CPU, seuil) ; et, si vous gardez 1min.ai, clé, modèle, avertissement RGPD, coût réel, qualité des verdicts (ce client n'a été exercé que contre un serveur simulé).
6. **Sauvegarde hors site** vers votre ZimaOS (SMB, débit via Tailscale) et **restauration** complète sur une machine de secours.
7. **Reconnaissance de visages** : qualité sur vos caméras (distance, angle, nuit), seuils, texte des notifications.
8. **Pare-feu, fail2ban, démarrage de chaque service durci** sur Debian : `nft list ruleset`, `fail2ban-client status nvr-auth`, `systemctl status …`.
9. **Essai de 72 h** : `docs/ESSAI_72H.md`.

## Licence et composants tiers

Binaires et modèles figés avec somme de contrôle SHA-256 (`packaging/pins.env`, `core/requirements.lock`) : go2rtc (MIT), OpenCV Zoo YuNet (MIT) et SFace (Apache-2.0), smbprotocol, ldap3, cryptography, etc.
`pytapo` (GPL-3.0 via python-kasa) est **optionnel** et désactivé par défaut (lumière/sirène Tapo, non fonctionnel sur les modèles testés).
