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


## Lot 5b : détection de mouvement et événements

### Fait
- **Détection locale** (`nvr-core`, NumPy) sur le flux **secondaire** (160×90 gris, 4 images/s, un FFmpeg par caméra) : comparaison avec l'image d'il y a 0,5 s, filtre spatial anti-bruit (bloc 2×2 compté si ≥ 3 pixels sur 4 changés), **zones actives** et **masques** (vie privée, voie publique, voisins) en rectangles normalisés, **sensibilité** 1–10, durée de calme avant clôture, prolongation si le mouvement reprend dans les 10 s.
- **Ignorés** : changement global de l'image (> 55 % : lumière, bascule jour/nuit), et **tout mouvement PTZ** (manuel ou patrouille) plus 5 s : la détection se met en pause et repart sans fausse alerte.
- **Événement** : ligne en base (caméra, début, fin, type, confiance, cadre), **image pleine résolution** (flux principal) capturée à la détection, **vignette** 320 px, **clip** assemblé SANS réencodage avec **pré/post-enregistrement** réglables (5 s / 15 s par défaut) depuis les segments (enregistrement continu) ou, sans enregistrement continu, depuis un **tampon glissant** de segments de 2 s en mémoire (`/run/nvr-core/ring`, 150 s conservées) : rien n'est écrit durablement hors événement.
- **Cadre autour de l'objet** : fourni seulement si la région en mouvement est compacte et bien remplie ; sinon aucun cadre (jamais un faux cadre). C'est l'enveloppe du mouvement, pas une classification (l'IA de la phase 5 précisera).
- **Page « Événements »** : galerie (vignettes), filtres caméra / type / jour / verrouillés, pagination, détail (image + cadre superposé, clip, durée, confiance), précédent / suivant (flèches du clavier aussi), « Relire » (ouvre la relecture 5 s avant l'événement), verrouillage.
- **Verrouillage** : l'événement, ses fichiers ET les segments de la relecture voisins ne sont plus purgés ; le déverrouillage ne libère que ce qu'aucun autre événement verrouillé ne protège. Droit requis : administrateur ou droit « export » (jamais pour un « viewer »).
- **Direct** : la case de la caméra est **mise en évidence 8 s** à chaque nouvel événement (sondage léger toutes les 4 s).
- Réglages par caméra dans l'écran Caméras : détection, sensibilité, secondes avant / après. L'API accepte déjà zones et masques (l'éditeur graphique arrive en 5c).
- Droits : liste, détail, image, vignette, clip filtrés par caméra autorisée côté serveur ; fichiers servis par Nginx (`X-Accel-Redirect`, hors webroot) ; aucun chemin disque dans les réponses.

### Vérifié
pytest 140 : analyseur sur images synthétiques (bruit, objet qui passe, objet immobile, lumière, zones, masques, sensibilité, prolongation, cadre fiable) ; **FFmpeg / go2rtc / caméra simulée réels** : événement complet avec clip de la bonne durée, clip issu du tampon glissant sans enregistrement durable, pause pendant le PTZ, rien d'écrit sans volume ; Pest 151 ; **essai navigateur de bout en bout** (71 vérifications) : détection réelle → case mise en évidence → galerie → image 1280 px → clip lu → verrouillage des segments → « Relire ».
Défauts trouvés par ces essais : effet « fantôme » du fond adaptatif (événement qui ne se fermait pas) → remplacé par la comparaison à 0,5 s ; réponses périmées de la galerie après changement rapide de filtres ; cadre SVG jamais affiché.

### Non vérifié (vraies caméras)
Sensibilité réelle : dépend de la scène (arbres, pluie, insectes, phares). Réglez la sensibilité et utilisez zones/masques ; vérifiez les faux positifs de nuit (vision infrarouge). Qualité de l'image capturée pendant un mouvement rapide ; coût CPU de 4 détecteurs sur la VM.

### Limites connues
Les zones et masques ne se dessinent pas encore (5c). Les types « personne / véhicule / animal / colis » n'apparaissent qu'avec l'IA (phase 5). Un clip d'un événement très long est limité par le tampon (150 s) en l'absence d'enregistrement continu.
