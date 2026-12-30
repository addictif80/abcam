# Sauvegarde hors site

Les copies partent **à la volée** vers un **partage réseau SMB** d'un autre lieu (ZimaOS, Synology, Windows, Samba…), **chiffrées avant l'envoi**. Aucun outil tiers : tout est dans NVR
(`nvr-core` envoie, le panneau règle). Le réglage se fait dans **Administration → Sauvegarde** (super-administrateur, connexion récente).

## Ce qui est copié

| Quoi | Quand |
|---|---|
| Image, vignette, image annotée et **clip de chaque événement** | dès leur création (priorité maximale) |
| Un événement ou une plage **verrouillés** : leurs fichiers et les **segments de la relecture** | dès le verrouillage |
| **Base de données** (`nvr-AAAAMMJJ.sql`) et **configuration + clés** (`cfg-AAAAMMJJ.tar`) | chaque nuit vers 3 h 15 (service `nvr-dump`), envoyés dans l'heure |
| Ancre d'intégrité (tête de la chaîne signée) | toutes les 6 h |

À l'activation, ce qui existe déjà et compte (événements encore présents, éléments verrouillés) est rattrapé en tâche de fond. Les enregistrements continus **non verrouillés** ne sont pas
copiés (≈ 85 Go/jour pour 4 caméras) : verrouillez ce qui doit survivre. Si un fichier est purgé avant son envoi, il est simplement ignoré.

## Mise en place (5 minutes)

1. **Sur le serveur de destination** (ZimaOS par exemple) : activer le partage SMB, créer un partage (ex. `sauvegardes`) et un **utilisateur dédié** qui n'a accès qu'à ce partage.
2. **Réseau** : le NVR doit joindre le port TCP **445** du serveur. Entre deux sites, utilisez **Tailscale** (adresse `100.x.y.z` ou nom `.ts.net`). Ne jamais exposer SMB sur Internet.
3. **Dans le panneau** : adresse, utilisateur, mot de passe → *Se connecter et lister les partages* → choisir le partage → naviguer ou créer le dossier → *Tester l'écriture* → *Enregistrer et activer*.
4. **Noter la clé de chiffrement** (`NVRK-…`) affichée **une seule fois** : gestionnaire de mots de passe ou papier, **hors de cette machine**. Elle se réaffiche ensuite sur demande
   (connexion récente exigée, action journalisée), mais si la machine est perdue, seule votre copie vous sauve : **sans elle, les copies sont illisibles**.

## Chiffrement

Format `NVRE1` : flux découpé en blocs de 1 Mo, chiffrés en AES-256-GCM avec une clé propre à chaque fichier (elle-même protégée par la clé générale). Chaque bloc est lié à sa position,
au chemin du fichier et à l'en-tête : une copie **modifiée, tronquée, réordonnée, dupliquée ou renommée** est refusée au déchiffrement. Le dernier bloc contient la taille et l'empreinte
SHA-256 du fichier d'origine. Le serveur de destination ne voit que des noms de dossiers et des blocs chiffrés.

## Fiabilité (de la copie et des enregistrements)

- **Envoi atomique** : écrit sous un nom temporaire puis renommé ; reprise automatique après coupure (attente croissante jusqu'à 5 min). Identifiants refusés : l'envoi **s'arrête**
  (on n'insiste pas, un serveur peut verrouiller le compte) jusqu'à ce que vous corrigiez.
- **Quotidien** : présence et taille de tout ce qui est parti dans les 14 derniers jours + relecture complète (déchiffrement, empreinte) d'un échantillon.
- **Mensuel** : essai de restauration — un échantillon est relu, déchiffré et comparé au registre, au **journal d'intégrité** et au fichier local ; la dernière base est déchiffrée et sa structure contrôlée.
- **Intégrité locale (quotidien)** : chaîne signée (HMAC, clé hors base) et empreinte de **tous les fichiers verrouillés** + un échantillon du reste ; la tête de chaîne déposée hors site
  permet de détecter une **base réécrite** après coup.
- **Alertes** (notification aux administrateurs) : destination injoignable > 30 min, identifiants refusés, fichiers en attente > 6 h, fichiers en échec, vérification ou restauration en
  échec, intégrité compromise, aucune base exportée depuis 36 h, service arrêté.

## Restaurer (machine de secours, après un sinistre)

Sur une machine avec le dépôt NVR installé (venv Python) et **votre clé** :

```bash
/opt/nvr/venv/bin/python -m nvr_core.offsite list    --host 100.x.y.z --user nvr --share sauvegardes
/opt/nvr/venv/bin/python -m nvr_core.offsite restore --host 100.x.y.z --user nvr --share sauvegardes --folder NVR-Maison --out ./restauration
#   demande la clé (NVRK-…) puis le mot de passe ; --prefix vol/ev/ ne restaure que les événements
```

Les fichiers sont déchiffrés **et vérifiés** (empreinte) ; un fichier altéré est signalé et jamais écrit en partie. Résultat : `restauration/vol/…` (événements, segments verrouillés),
`restauration/dump/nvr-….sql` (base : `mariadb nvr < nvr-….sql`) et `restauration/dump/cfg-….tar` (configuration, clés : à remettre dans `/etc/nvr`).

## Reconnaissance de visages
La base exportée chaque nuit contient les empreintes de visages (données biométriques, voir VISAGES.md). Elle part **chiffrée** comme le reste. Effacer une personne dans NVR ne supprime pas les copies déjà envoyées : supprimez-les à destination si nécessaire.

## Limites à connaître

- La clé de chiffrement est **sur le NVR** (elle doit y être pour chiffrer). La copie protège contre la perte du NVR, le vol ou la compromission du **serveur de destination** ; elle ne protège
  **pas** contre un attaquant qui prendrait la main sur le NVR lui-même (il pourrait lire la clé et supprimer les copies). Compte dédié, partage à droits limités, et idéalement
  instantanés (snapshots) côté destination.
- SMB passe par la bibliothèque `smbprotocol` : SMB 2.0.2 à 3.1.1, **signature** et **chiffrement SMB3** (y compris quand le serveur les impose, comme sur les NAS récents). Ne jamais exposer le port 445
  sur Internet : passez par Tailscale/VPN. Le contenu est de toute façon déjà chiffré par NVR avant l'envoi.
- Si une erreur « Réponse inattendue du serveur » s'affiche, elle est suivie d'un **détail technique** (nom de l'exception, code NT), sans adresse ni identifiant : communiquez-le pour le diagnostic.
- Pas de suppression à destination : la rétention de la copie est à gérer sur le serveur (la copie se remplit tant qu'on ne purge pas).

## Ce qui a été éprouvé, et ce qu'il vous reste à tester

Éprouvé automatiquement, contre un **vrai serveur Samba** : liste des partages et dossiers, création, envoi/relecture, coupure et reprise, mauvais identifiants, altération de chaque octet,
verrouillage, vérification, essai de restauration, restauration complète, alertes, parcours complet dans un vrai navigateur.
**À tester par vous** : sur votre ZimaOS (compatibilité SMB du serveur, droits du compte, débit réel via Tailscale), une restauration complète depuis une autre machine, et le rattrapage sur
vos vraies données.

## Dépannage : « aucune exportation de la base envoyée depuis … »

L'export de la base est fait chaque nuit par `nvr-dump`, puis lu et envoyé par `nvr-core`. Si l'alerte persiste alors que `systemctl status nvr-dump.service` montre un succès et que
`/var/lib/nvr/dumps` contient des fichiers, c'est presque toujours une affaire de **droits** : `nvr-core` ne peut pas lire les fichiers.

```bash
ls -la /var/lib/nvr/dumps                                 # le dossier doit être « drwxr-s--- nvr-dump nvr-core » (le « s » = bit setgid) et les fichiers du groupe nvr-core
runuser -u nvr-core -- head -c 20 /var/lib/nvr/dumps/nvr-*.sql >/dev/null && echo lisible || echo ILLISIBLE
```
Correction immédiate (puis `./install.sh` la rend définitive) :
```bash
chmod 2750 /var/lib/nvr/dumps
chgrp nvr-core /var/lib/nvr/dumps/*
```
Les fichiers en échec sont repris tout seuls ; sinon, le bouton **« Relancer les envois en échec »** de **Administration → Sauvegarde**. Depuis la version qui suit cette correction, l'écran le dit explicitement
(« export(s) de la base illisible(s) par nvr-core »).
