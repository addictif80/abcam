# Sauvegarde hors site et intégrité des enregistrements

> État : code et tests écrits ; `restic` RÉEL testé sur un dépôt **local** (sauvegarde, rotation, contrôle, corruption détectée, essai de restauration, altérations détectées). **Jamais essayé** vers votre NAS / stockage distant ni avec votre vraie base MariaDB (`mariadb-dump`) : voir « À tester chez vous ».

## Ce qui est sauvegardé
| Oui | Non |
|---|---|
| Événements et segments **verrouillés** : images, vignettes, clips, vidéos | Les 7 jours d'enregistrement continu qui tournent (plusieurs To, se renouvellent) |
| La base de données (comptes, droits, réglages chiffrés, métadonnées) | Les certificats TLS internes (régénérables) |
| La configuration et les **clés** (`/etc/nvr`, sans `backup.env`) : sans elles les secrets chiffrés de la base sont illisibles | Le mot de passe de la sauvegarde lui-même (il faut l'avoir **ailleurs**) |
| L'**ancre d'intégrité** (tête de la chaîne signée) | |

## Principes
* **Chiffrée côté client** (restic : AES-256 + Poly1305). Le serveur distant ne voit que des blocs chiffrés. Le mot de passe est généré par `setup`, affiché **une seule fois** ; sans lui la sauvegarde est définitivement illisible. Il est aussi dans `/etc/nvr/backup.env` (root:nvr-backup 0640) — c'est précisément ce qu'on perd en cas de sinistre : **gardez-le dans votre gestionnaire de mots de passe**.
* **Aucun secret ne passe par le web.** La destination et ses identifiants se règlent en ligne de commande (root). Le panneau affiche l'état et dépose des demandes (`/var/lib/nvr/backup-req`) ; un service dédié sans droit root (`nvr-backup`, lecture seule sur `/mnt/nvr` et `/etc/nvr`, priorité minimale) les exécute.
* **Jamais bloquant pour l'enregistrement** : priorité CPU/disque minimale, plafond CPU 60 %, limite d'envoi réglable.
* La base exportée (qui contient des empreintes de mots de passe) n'est jamais laissée sur le disque après la sauvegarde.

## Stockage S3 sur un serveur ZimaOS (MinIO)
ZimaOS n'embarque pas de S3 en natif : on y installe **MinIO** (application du catalogue, si elle y figure ; sinon un conteneur MinIO). Les conteneurs tournent sur le serveur ZimaOS, pas sur la VM du panneau (la règle « pas de Docker » concerne la VM). Pour que la copie soit « hors site », ce serveur doit être **ailleurs** (autre lieu, joint par Tailscale).
1. Installez MinIO ; définissez un utilisateur et un mot de passe **administrateur** (à ne pas réutiliser) ; ports 9000 (API S3) et 9001 (console). Pointez son stockage vers le disque voulu.
2. Console MinIO → créez un **bucket** `nvr-backup`. N'activez pas le verrouillage d'objets (il empêche la rotation et le nettoyage de `restic`).
3. Créez une **clé d'accès dédiée** (Access Key + Secret Key) restreinte à ce bucket (politique lecture/écriture sur `nvr-backup` seulement), jamais l'administrateur.
4. Sur la VM : `setup` → choix 2 → point d'accès `http://ADRESSE-TAILSCALE-ZIMAOS:9000` → bucket `nvr-backup` → la clé dédiée → région vide. (En clair sur Tailscale : le trafic est chiffré par WireGuard et la sauvegarde est de toute façon chiffrée par restic.)
5. Pare-feu : n'exposez 9000/9001 ni sur Internet ni sur le réseau local ; Tailscale uniquement.

## Installation
```bash
cd /root/abcam && git pull && NVR_REF=claude/inspiring-cerf-nyui6c ./install.sh      # installe restic, l'utilisateur nvr-backup, les minuteries
sudo /opt/nvr/venv/bin/python -m nvr_core.backup setup                                 # choisit la destination, génère et initialise le dépôt
sudo systemctl start nvr-backup@run.service && journalctl -u nvr-backup@run -f         # première sauvegarde
```
Destinations : **1) serveur SSH / NAS (SFTP)**, par exemple via Tailscale : une clé dédiée est générée, vous l'autorisez sur le serveur et **confirmez l'empreinte** du serveur (pas de confiance au premier contact) ; **2) stockage S3** (Backblaze B2, Wasabi…) ; **3) serveur restic REST** ; **4) dossier local** (essai seulement).

Planification : sauvegarde 3 h 20 (+ vérification d'intégrité locale) · vérification d'intégrité 4 h 40 · contrôle du dépôt 5 h 10 chaque jour (`restic check` sur 1/7 des données : tout le dépôt est relu en une semaine) · **essai de restauration le 1er du mois**. Conservation : 14 quotidiennes, 8 hebdomadaires, 12 mensuelles ; nettoyage physique le dimanche.

## Fiabilité : comment on sait que la sauvegarde est bonne
1. **Chaque sauvegarde** relit le dépôt (`restic cat config`) avant d'écrire, refuse une base exportée vide, et échoue bruyamment sinon.
2. **Contrôle du dépôt** (`restic check`) : détecte tout bloc altéré ou manquant (testé : un octet changé dans le dépôt → échec).
3. **Essai de restauration mensuel** : un échantillon (≤ 20 fichiers, ≤ 400 Mo) est restauré dans un dossier temporaire, puis (a) l'export de la base est contrôlé (structure complète, fin de fichier), (b) l'ancre d'intégrité est vérifiée (signature) et comparée à la base locale, (c) chaque fichier restauré est comparé au **journal d'intégrité** et au **fichier sur le disque**. Un fichier qui diffère → échec et alerte.
4. **Alertes** (notification aux administrateurs, une fois par problème) : aucune sauvegarde réussie depuis 36 h, échec de sauvegarde / contrôle / restauration, intégrité compromise.

## Intégrité des enregistrements : « ont-ils été trafiqués ? »
* À la création de chaque segment, clip et image, son **empreinte SHA-256** est inscrite dans `integrity_log`. Chaque ligne porte un **HMAC-SHA256** qui couvre son contenu **et** le code de la ligne précédente (chaîne). La clé est **hors base** (`/etc/nvr/secrets/integrity.key`).
* **Détecté** (testé) : un fichier modifié, remplacé ou tronqué ; un fichier supprimé hors purge (les suppressions de la rétention sont inscrites) ; une ligne du journal modifiée, retirée, insérée ou réordonnée ; un mauvais jeu de clés.
* **Vérification** quotidienne : toute la chaîne, **tous les fichiers verrouillés**, plus un échantillon (10 %) du reste. Vérification complète à la demande depuis l'écran.
* **Ancre hors site** : chaque sauvegarde embarque la tête de chaîne, signée. Quelqu'un qui possède la clé **et** la base peut recalculer toute la chaîne localement — mais elle ne contiendra plus la tête enregistrée hors site : **détecté** (testé). C'est ce qui rend le contrôle utile contre un attaquant ayant pris la machine.
* **Limite importante** : si le dépôt distant accepte l'effacement par ce serveur, un attaquant maître de la machine peut aussi supprimer les sauvegardes. Pour que la protection tienne dans ce cas, utilisez un dépôt en **ajout seul** : `rest-server --append-only` (option 3), ou le verrouillage d'objets S3 (« object lock »). Dans ce mode, la rotation (`forget`) est refusée par le serveur : le panneau l'affiche comme « refusé (dépôt en ajout seul ?) », ce qui est normal ; le nettoyage se fait alors depuis une autre machine.
* **Référence initiale** : sur un système déjà en service, les fichiers existants sont inscrits à la date de l'installation : une altération **antérieure** n'est pas détectable.

## Restaurer après un sinistre
Sur une machine neuve (même version du panneau) :
```bash
cd /root/abcam && NVR_REF=claude/inspiring-cerf-nyui6c ./install.sh
export RESTIC_REPOSITORY='sftp:utilisateur@nas:/chemin'      # ou s3:… / rest:… (identifiants AWS_* si S3 ; pour SFTP, recopiez la clé si besoin)
export RESTIC_PASSWORD='…le mot de passe de votre gestionnaire…'
restic snapshots                                              # liste
restic restore latest --target /tmp/restauration              # tout, sous /tmp/restauration/…
systemctl stop nvr-core nvr-queue nvr-notifier nvr-scheduler.timer php8.4-fpm
# 1. clés et configuration : AVANT la base (les secrets chiffrés en dépendent)
cp -a /tmp/restauration/etc/nvr/secrets/. /etc/nvr/secrets/ && cp /tmp/restauration/etc/nvr/*.json /etc/nvr/ 2>/dev/null
# 2. base de données
mariadb -e 'DROP DATABASE nvr; CREATE DATABASE nvr CHARACTER SET utf8mb4' && mariadb nvr < "$(find /tmp/restauration -name nvr.sql)"
./install.sh                                                  # recrée les droits MariaDB et relance les services
# 3. fichiers verrouillés
rsync -a /tmp/restauration/mnt/nvr/ /mnt/nvr/ && chown -R nvr-core:nvr-stream /mnt/nvr/rec /mnt/nvr/ev
sudo -u nvr-backup /opt/nvr/venv/bin/python -m nvr_core.backup verify
```
**Entraînez-vous** : lancez l'essai de restauration depuis l'écran (ou `restore-test`) et, au moins une fois, une restauration complète sur une machine de test.

## Que faire si l'intégrité est compromise
Une alerte « INTÉGRITÉ » signifie : chaîne rompue, ancre hors site absente, fichier modifié ou disparu. **Ne purgez rien et ne réécrivez pas la base.** (1) Isolez la machine du réseau si une intrusion est possible. (2) Comparez avec la sauvegarde hors site : `restic restore latest --include <fichier>` puis comparez au fichier local. (3) La copie hors site (si le dépôt est en ajout seul) fait foi. (4) Conservez les journaux (`journalctl`, table `audit_log`). (5) Changez le mot de passe du dépôt et les identifiants du serveur distant après une intrusion avérée.

## À tester chez vous (non vérifié ici)
1. `setup` avec **votre** destination réelle (SFTP par Tailscale ou S3), en particulier la clé SSH dédiée et l'empreinte du serveur.
2. Une première sauvegarde complète, sa durée et son volume, avec **vos** fichiers verrouillés ; ajustez la limite d'envoi si besoin.
3. `mariadb-dump` avec le compte `nvr-backup` (droits SELECT, SHOW VIEW, TRIGGER, EVENT) sur votre base réelle.
4. L'essai de restauration depuis l'écran, puis une **restauration complète** sur une machine de test.
5. Une vérification d'intégrité sur vos vraies vidéos (durée de lecture de l'échantillon).
6. Si vous voulez la protection « ajout seul » : la configuration du serveur distant (rest-server ou object lock) est de votre côté.

## Limites connues
* Les enregistrements continus (7 jours) ne sont pas sauvegardés : verrouillez ce qui compte (événement, signet, export).
* Un export ou une restauration de très gros volumes dépend de la liaison ; le dépôt est dédupliqué (seuls les blocs nouveaux partent).
* La clé d'intégrité (`/etc/nvr/secrets/integrity.key`) est sauvegardée avec le reste : si vous la perdez **et** n'avez pas la sauvegarde, le journal devient invérifiable (les enregistrements restent lisibles).
