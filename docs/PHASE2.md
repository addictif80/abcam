# Phase 2 — enregistrement et relecture

## Lot 5a : enregistrement continu, index, purge, relecture par segments

### Fait
- **Enregistrement** par `nvr-core` : un FFmpeg **supervisé** par caméra, vidéo **non réencodée** (`-c:v copy`), audio désactivé par défaut (PCM A-law → AAC si activé), segments **MP4 fragmentés** (un arrêt brutal ne perd que les dernières secondes) alignés sur l'horloge, nom `rec/cam<ID>/AAAAMMJJTHHMMSSZ.mp4` (UTC). Source = le flux local de go2rtc : **une seule connexion** à la caméra.
- **Supervision** : relance progressive (1, 2, 4 … 60 s), détection d'un **flux figé** (fichier qui ne grossit plus depuis 30 s), arrêt immédiat si le volume disparaît ou est plein, reprise automatique.
- **Garde-fous** : aucune écriture ni suppression si `/mnt/nvr` n'est pas monté et initialisé ; seuil d'espace libre (3 % ou 5 Go) : purge des plus anciens segments non verrouillés, sinon arrêt des écritures.
- **Base** : `segments`, `events`, `bookmarks` (migrations Laravel) ; `nvr-core` écrit dans MariaDB avec un compte **à droits minimaux** (SELECT cameras/settings ; SELECT/INSERT/UPDATE/DELETE segments/events), authentification par utilisateur système.
- **Purge** à N jours (défaut 7, réglable 1–365) des segments et événements **non verrouillés** (fichiers compris) ; **réconciliation** disque ↔ base toutes les 5 min (ligne sans fichier supprimée sauf verrouillée ; fichier sans ligne indexé après un crash ; fichier vide supprimé).
- **Relecture** (`/lecture`) : choix de caméra et de jour (heure locale Europe/Paris), chronologie du jour, lecture continue à travers les segments (suivant préchargé), vitesses 0,5× à 16×, ±10 s, ±1 min, image par image, retour au direct. Fichiers servis par **Nginx (X-Accel-Redirect)** après contrôle du droit « voir » ; aucun chemin disque exposé.
- Réglages dans l'écran Caméras : mode d'enregistrement (arrêté / continu), audio, conservation, état du stockage.

### Vérifié
pytest 126 (+ FFmpeg, go2rtc et fausse caméra réels : relance après `kill -9`, flux figé par `SIGSTOP`, volume retiré/remis, disque plein) ; **les mêmes tests contre un vrai MariaDB** avec le compte à droits minimaux (qui ne peut ni lire `users` ni modifier `cameras`) ; Pest 133 ; essai navigateur de bout en bout : 8 segments contigus enregistrés puis relus (image décodée, bascule de segment, ×2, −10 s/+10 s, image par image, navigation de jour, plage d'octets 206), droits refusés (403) pour un compte sans accès.
Défauts trouvés par ces essais : chevauchement de 2 s du premier segment après un démarrage (rogné en base) ; identifiants HTML invalides pour les sélecteurs.

### Non vérifié (vraies caméras / VM)
Débit réel des flux principaux Tapo et intervalle d'images clés (la durée des segments suit les images clés) ; audio réel ; comportement sur le disque réel de 2 To ; démarrage sous systemd durci (`MemoryDenyWriteExecute` levé pour `nvr-core`, FFmpeg étant un processus enfant) ; Safari/iOS pour les MP4 fragmentés.

### À venir
- 5b : détection de mouvement locale (flux secondaire, zones, sensibilité), événements (image, vignette, clip avec pré/post-roll, tampon glissant).
- 5c : chronologie complète (zoom minute→jour, calendrier, marqueurs d'événements, vignettes, lecture synchronisée de plusieurs caméras), export d'extraits, instantanés, signets, verrouillage.
- 5d : enregistrement sur événement et par planning hebdomadaire.
