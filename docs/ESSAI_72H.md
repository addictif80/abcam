# Essai de 72 heures (à faire par vous, sur la VM)

Avant de considérer l'installation comme livrée, laissez-la tourner **72 heures avec vos vraies caméras** en provoquant des pannes. **Rien de tout cela n'a été exécuté par l'assistant** :
il n'a accès ni à votre VM ni à vos caméras. Ce document donne la procédure, ce qu'on attend de chaque panne (d'après la conception), et un tableau à remplir.

> ⚠ Ces essais provoquent des coupures : faites-les à un moment où une interruption est acceptable, jamais pendant une absence où l'enregistrement compte.
> Aucune de ces commandes n'est lancée par le NVR lui-même.

## 0. Préparation (10 minutes)

1. Installation à jour : `cd /root/abcam && git pull && ./install.sh` ; vérifiez `systemctl status go2rtc nvr-core nvr-queue nvr-notifier nginx mariadb fail2ban`.
2. Une sauvegarde hors site **fonctionnelle** (Administration → Sauvegarde : « Tester ») et une **restauration d'essai** réussie (docs/SAUVEGARDE.md).
3. Notez : version, espace libre de `/mnt/nvr` (`df -h /mnt/nvr`), nombre de caméras en ligne.
4. Lancez l'observateur (lecture seule, une ligne par minute) dans `tmux` : `tools/soak/watch.sh /var/tmp/essai72h.log`.
5. Gardez un téléphone **sur le réseau local** et un **en 4G/5G** : vérifiez le direct (WebRTC puis MSE) et la réception d'une notification pendant toute la durée.

## 1. Fonctionnement normal (24 premières heures, sans rien provoquer)

À constater : aucune ligne `inactive`/`failed` dans le journal, caméras `recording`, aucun redémarrage de `nvr-core` (`journalctl -u nvr-core --since "-24h" | grep -i "start"`), pas de trou dans la relecture,
mémoire stable (`free -m` à 3 moments), disque qui se stabilise à la rétention (7 jours) grâce à la purge.

## 2. Pannes à provoquer (24 h → 60 h)

| # | Panne | Comment | Ce qu'on attend (d'après la conception) | Constaté |
|---|---|---|---|---|
| 1 | **Une caméra injoignable** 10 min | débrancher son alimentation / couper son port | état `backoff` (reconnexion progressive), les autres caméras continuent, alerte « caméra hors ligne » ; retour automatique à `recording` au rebranchement ; **trou** dans la relecture seulement pour cette caméra |  |
| 2 | **Flux figé** | coupez le flux sans couper la liaison (par exemple, `iptables`/pare-feu du routeur qui jette les paquets RTSP de cette caméra) | « flux figé » détecté en quelques secondes, processus relancé ; pas de segment corrompu laissé dans la base |  |
| 3 | **Coupure réseau de la VM** 5 min, puis 30 min | débrancher le réseau virtuel dans Proxmox | enregistrement **continu** (les caméras sont sur le même réseau) ; le panneau est inaccessible de l'extérieur ; les alertes push sont **envoyées dès que le réseau revient** (à constater : leur nombre et leur ordre) ; la sauvegarde hors site reprend (file d'attente) |  |
| 4 | **Coupure du lien entre sites** (Tailscale) 1 h | arrêter `tailscaled` sur la VM | l'annuaire (LDAP) est injoignable : par prudence les comptes de l'annuaire **ne sont plus acceptés au-delà de 15 minutes** après la dernière vérification réussie (les droits ne peuvent plus être confirmés) ; une nouvelle connexion LDAP **échoue proprement** (message, pas d'erreur 500) ; le **compte local de secours** fonctionne ; retour normal dès que le lien revient. **Les caméras et l'enregistrement ne dépendent pas de l'annuaire** |  |
| 5 | **Redémarrage propre** de la VM | `reboot` | tous les services repartent seuls ; enregistrement reprend en moins de 2 minutes ; aucun segment orphelin (la réconciliation disque/base le confirme) |  |
| 6 | **Coupure brutale** (arrêt dur depuis Proxmox) | « Stop » (pas « Shutdown ») | au démarrage : MariaDB se répare seule, les segments incomplets sont ignorés ou retirés, **aucune écriture si `/mnt/nvr` n'est pas monté** |  |
| 7 | **Disque non monté** au démarrage | démonter `/mnt/nvr` puis redémarrer `nvr-core` (**ne pas** le faire pendant une absence) | état `volume_absent` ; **aucun fichier écrit** sur le disque système ; **aucune purge** ; alerte aux administrateurs ; remontage → reprise |  |
| 8 | **Disque plein** | remplir l'espace libre jusqu'au seuil avec un gros fichier **hors** des dossiers du NVR : `fallocate -l <taille> /mnt/nvr/_remplissage` (à supprimer ensuite !) | sous le seuil d'espace libre : purge des plus anciens segments **non verrouillés** pour libérer de la place ; si l'espace manque encore : état `disk_full`, alerte, **les éléments verrouillés ne sont jamais purgés** ; après suppression du fichier de remplissage : reprise automatique |  |
| 9 | **Base indisponible** 2 min | `systemctl stop mariadb` puis `start` | les fichiers **continuent d'être écrits** par FFmpeg ; le panneau affiche une erreur propre ; au retour, **à constater** : les minutes enregistrées pendant la panne réapparaissent-elles dans la relecture (réconciliation disque/base) ou y a-t-il un trou d'index ? Notez-le : c'est précisément ce que cet essai doit révéler |  |
| 10 | **Panne du partage de sauvegarde hors site** | éteindre le serveur SMB distant 1 h | file d'attente qui grossit, **alerte** « copie hors site en retard » ; reprise et rattrapage au retour ; aucun impact sur l'enregistrement |  |
| 11 | **Mise à jour depuis l'admin** (si une version plus récente existe) | Administration → Mises à jour | sauvegarde, installation, santé, journal ; **retour arrière** automatique en cas d'échec (vous pouvez le provoquer avec une branche de test, jamais sur la version en service sans sauvegarde) |  |
| 12 | **Attaque simulée** de connexion | 10 mauvais mots de passe depuis un appareil du réseau local | limitation de débit (message « trop de tentatives »), lignes `login_failed` dans l'audit ; **bannissement fail2ban** si l'accès est direct (`fail2ban-client status nvr-auth`) |  |

Après **chaque** panne : relancez `tools/soak/watch.sh` s'il s'est arrêté, notez l'heure, l'effet constaté (colonne « Constaté »), et vérifiez que le direct et la relecture fonctionnent encore.

## 3. Dernières heures (60 h → 72 h)

- Plus aucune manipulation : vérifier le **retour au calme** (aucun service en échec, caméras `recording`).
- Relecture de **plusieurs moments** pendant les pannes : les trous correspondent exactement aux pannes de la caméra concernée (rien d'inattendu ailleurs).
- `journalctl -p warning --since "-72h"` : lisez les avertissements ; chacun doit s'expliquer par une panne provoquée.
- Intégrité : Administration → Sauvegarde → **Vérifier l'intégrité** (chaîne des signatures, ancre hors site) : aucune anomalie.
- Restauration d'essai du dernier jeu de sauvegardes sur une VM jetable (docs/SAUVEGARDE.md).

## 4. Critères de réussite

- [ ] Aucun service `failed` hors des pannes provoquées ; aucun redémarrage inexpliqué.
- [ ] Chaque trou de relecture correspond à une panne provoquée.
- [ ] Après chaque panne, retour automatique **sans intervention** (sauf les cas où l'alerte demande une action).
- [ ] Aucune écriture sur le disque système quand `/mnt/nvr` est absent ; aucune purge dans ce cas.
- [ ] Les éléments verrouillés ont survécu au disque plein.
- [ ] Les notifications sont arrivées (réseau local et 4G/5G) après les coupures.
- [ ] Mémoire et espace disque stables sur 72 h.
- [ ] Restauration d'essai réussie.

Si un critère échoue : gardez le journal (`/var/tmp/essai72h.log`, `journalctl -u nvr-core -u go2rtc --since "-72h" > /var/tmp/journaux.txt`) et transmettez-les : ne corrigez pas à la main, pour que le correctif soit reproductible.
