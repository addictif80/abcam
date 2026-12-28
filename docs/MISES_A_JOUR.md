# Mises à jour

Depuis **Administration → Mises à jour** (super-administrateur, connexion récente), ou en ligne de commande avec `sudo nvr-update …`. Les versions sont les **étiquettes Git** `vX.Y.Z` du dépôt ; une branche n'est jamais suivie automatiquement.

## Ce qui se passe quand on clique sur « Mettre à jour »
1. Le panneau **dépose une demande** (action + version) dans `/var/lib/nvr/update-req/` : il n'exécute rien et n'a aucun droit root.
2. systemd (`nvr-update.path`) lance `nvr-update.service`, **en root**, qui **revalide tout** : propriétaire du fichier (utilisateur du panneau), taille, nom de version (`^v[0-9]+\.[0-9]+\.[0-9]+$`), existence de l'étiquette dans le dépôt configuré, version **plus récente** et **descendante du code installé**.
3. **Refus sans aucun changement** si : modifications locales dans `/opt/nvr/src`, moins de 1 Go libre, système déjà en défaut (service arrêté, site ou base injoignable), étiquette non signée (si vous exigez les signatures, voir plus bas).
4. **Copie de la base** (`/var/backups/nvr/pre-update-….sql.gz`, 0600, les 3 dernières conservées).
5. `git checkout` de l'étiquette, puis `install.sh` : paquets, `composer install`, dépendances Python, **migrations**, unités systemd, Nginx, redémarrage des services.
6. **Test de santé** (jusqu'à 150 s) : services actifs, Nginx/PHP/base (`/healthz` et `/connexion`), nvr-core, MariaDB.
7. **Au moindre échec, retour arrière automatique** : migrations de cette mise à jour annulées (sinon la base est restaurée depuis la copie), code précédent, réinstallation, nouveau test de santé. Le résultat (réussie / annulée / échec du retour) s'affiche dans l'historique, et les administrateurs reçoivent une notification.

Pendant la mise à jour, l'enregistrement et le site sont **brièvement interrompus** (redémarrages). La page se reconnecte toute seule.

## Publier une version (côté développeur)
```bash
git tag -a v0.2.0 -m "Corrections importantes
- PTZ plus réactif
- …"            # le message devient les notes affichées dans le panneau (texte brut)
git push origin v0.2.0
```
Le panneau affiche les notes et les titres des commits entre la version installée et la nouvelle. Seules les étiquettes `vX.Y.Z` strictes sont prises en compte (`v1.0`, `v1.0.0-rc1`, `latest` sont ignorées).

### Étiquettes signées (recommandé)
```bash
ssh-keygen -t ed25519 -f ~/.ssh/nvr-release                     # une clé de publication
git config gpg.format ssh; git config user.signingkey ~/.ssh/nvr-release
git tag -s v0.2.0 -m "notes"                                     # étiquette SIGNÉE
echo "vous@exemple.org $(cut -d' ' -f1,2 ~/.ssh/nvr-release.pub)" | sudo tee /etc/nvr/update_allowed_signers
```
Dès que `/etc/nvr/update_allowed_signers` existe, une étiquette non signée par l'une de ces clés est **refusée**. Sans ce fichier, la confiance repose sur le dépôt HTTPS configuré.

## Installation suivant une branche
Une installation faite avec `NVR_REF=<branche>` (développement) affiche « branche … » : aucune mise à jour par étiquette n'est proposée tant qu'une étiquette ne contient pas ce code. Pour suivre les versions : `sudo NVR_REF=v0.2.0 ./install.sh` une fois l'étiquette publiée.

## Ligne de commande (root)
| Commande | Effet |
|---|---|
| `nvr-update status` | état (version, mise à jour disponible, dernier résultat) |
| `nvr-update check` | cherche une version plus récente (ne modifie rien) |
| `nvr-update apply v0.2.0` | applique cette version (mêmes garde-fous) |
| `nvr-update rollback` | revient à la version d'avant la dernière mise à jour réussie |

Journal complet : `/var/log/nvr/update.log` (root). Vérification automatique chaque jour vers 5 h 40 ; notification des administrateurs quand une version est disponible ou qu'une mise à jour est annulée.

## Si le retour arrière automatique échoue (rare)
Le panneau affiche « intervention manuelle nécessaire ». En root :
```bash
cd /opt/nvr/src && git checkout --detach <version-précédente>      # visible dans nvr-update status (« prev »)
NVR_REF=<version-précédente> ./install.sh
# base à restaurer seulement si les migrations de la nouvelle version l'ont modifiée et ne s'annulent pas :
systemctl stop nvr-core nvr-queue nvr-notifier nvr-scheduler.timer
mariadb -e 'DROP DATABASE nvr; CREATE DATABASE nvr CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
zcat /var/backups/nvr/pre-update-….sql.gz | mariadb nvr
./install.sh                                                        # remet services et droits en conformité
```
La restauration de la base **perd** les données écrites depuis la copie (événements, lignes d'enregistrements : les fichiers vidéo restent sur le disque).

## Limites à connaître
- Le retour arrière **réinstalle** la version précédente : il faut donc que le réseau (paquets, PyPI) fonctionne encore. Une coupure réseau en pleine mise à jour peut laisser le retour arrière échouer ; la copie de la base et les commandes ci-dessus permettent de reprendre.
- Les flux vidéo déjà ouverts se reconnectent après le redémarrage ; un navigateur ouvert peut devoir être rechargé.
- Un nouveau paquet Debian installé par la nouvelle version n'est **pas** retiré au retour arrière (sans conséquence).
- La mise à jour exécute `install.sh` de la version choisie **en root** : n'installez que des versions de votre propre dépôt (signatures recommandées).

## Ce qui a été éprouvé, et ce qu'il vous reste à tester
Éprouvé automatiquement avec un dépôt Git réel (origine + copie installée) : proposition de la dernière version et notes, étiquettes invalides ou hors historique ignorées, refus sans changement (valeurs piégées, version plus ancienne, modifications locales, système en défaut, disque), succès,
échec d'installation, échec du test de santé avec annulation des migrations, restauration de la base en dernier recours, échec du retour arrière signalé, une seule opération à la fois, demandes falsifiées ou trop grosses ou en lien symbolique ignorées, étiquettes signées, retour manuel ;
et dans un vrai navigateur : version proposée, notes affichées en texte brut, demande déposée, progression en direct, succès puis échec avec retour arrière.
**À tester par vous** (sur la VM) : une vraie mise à jour entre deux étiquettes (`install.sh` réel, services réels, test de santé réel), le retour arrière réel (publiez une étiquette volontairement cassée pour voir), les notifications, et le temps d'interruption de l'enregistrement.
