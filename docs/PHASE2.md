# Phase 2 — enregistrement et relecture

## Lot 5a : enregistrement continu, index, purge, relecture par segments

### Fait
- **Enregistrement** par `nvr-core` : un FFmpeg **supervisé** par caméra, vidéo **non réencodée** (`-c:v copy`), audio désactivé par défaut (PCM A-law → AAC si activé), segments **MP4 fragmentés** (un arrêt brutal ne perd que les dernières secondes) alignés sur l'horloge, nom `rec/cam<ID>/AAAAMMJJTHHMMSSZ.mp4` (UTC). Source = le flux local de go2rtc : **une seule connexion** à la caméra.
- **Supervision** : relance progressive (1, 2, 4 … 60 s), détection d'un **flux figé** (fichier qui ne grossit plus depuis 30 s), arrêt immédiat si le volume disparaît ou est plein, reprise automatique.
- **Garde-fous** : aucune écriture ni suppression si `/mnt/nvr` n'est pas monté et initialisé ; seuil d'espace libre (3 % ou 5 Go) : purge des plus anciens segments non verrouillés, sinon arrêt des écritures.
- **Base** : `segments`, `events`, `bookmarks` (migrations Laravel) ; `nvr-core` écrit dans MariaDB avec un compte **à droits minimaux** (SELECT cameras/settings ; SELECT/INSERT/UPDATE/DELETE segments/events), authentification par utilisateur système.
- **Purge** à N jours (défaut 7, réglable 1–365) des segments et événements **non verrouillés** (fichiers compris) ; **réconciliation** disque ↔ base toutes les 5 min (ligne sans fichier supprimée sauf verrouillée ; fichier sans ligne indexé après un crash ; fichier vide supprimé).
- **Relecture** (`/lecture`) : choix de caméra et de jour (heure locale Europe/Paris), chronologie du jour, lecture continue à travers les segments (suivant préchargé), vitesses ×0,5, ×1, ×1,5, ×2, ×4, ×8, ×16 **en avant** et ×1, ×1,5, ×2, ×4, ×8, ×16 **en arrière** (le lecteur HTML ne sait pas reculer : l'horloge recule et la vidéo, en pause, est replacée à chaque pas ; la lecture s'arrête proprement au début des enregistrements ; pas de son en arrière ni au-delà de ×2), ±10 s, ±1 min, image par image, retour au direct. Fichiers servis par **Nginx (X-Accel-Redirect)** après contrôle du droit « voir » ; aucun chemin disque exposé.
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
- **Détection locale** (`nvr-core`, NumPy) sur le flux **secondaire** (160×90 gris, 4 images/s, un FFmpeg par caméra) : comparaison avec l'image d'il y a 0,5 s, filtre spatial anti-bruit (bloc 2×2 compté si ≥ 3 pixels sur 4 changés), **zones actives** et **masques** (vie privée, voie publique, voisins) en **formes libres** (polygones de 3 à 32 points normalisés ; les anciens rectangles restent acceptés), **sensibilité** 1–10, durée de calme avant clôture, prolongation si le mouvement reprend dans les 10 s.
- **Ignorés** : changement global de l'image (> 55 % : lumière, bascule jour/nuit), et **tout mouvement PTZ** (manuel ou patrouille) plus 5 s : la détection se met en pause et repart sans fausse alerte.
- **Événement** : ligne en base (caméra, début, fin, type, confiance, cadre), **image pleine résolution** (flux principal) capturée à la détection, **vignette** 320 px, **clip** assemblé SANS réencodage avec **pré/post-enregistrement** réglables (5 s / 15 s par défaut) depuis les segments (enregistrement continu) ou, sans enregistrement continu, depuis un **tampon glissant** de segments de 2 s en mémoire (`/run/nvr-core/ring`, 150 s conservées) : rien n'est écrit durablement hors événement.
- **Cadre autour de l'objet** : fourni seulement si la région en mouvement est compacte et bien remplie ; sinon aucun cadre (jamais un faux cadre). C'est l'enveloppe du mouvement, pas une classification (l'IA de la phase 5 précisera).
- **Page « Événements »** : galerie (vignettes), filtres caméra / type / jour / verrouillés, pagination, détail (image + cadre superposé, clip, durée, confiance), précédent / suivant (flèches du clavier aussi), « Relire » (ouvre la relecture 5 s avant l'événement), verrouillage.
- **Verrouillage** : l'événement, ses fichiers ET les segments de la relecture voisins ne sont plus purgés ; le déverrouillage ne libère que ce qu'aucun autre événement verrouillé ne protège. **« 🔒 Conserver » dans la relecture** (plage marquée, ou ± 30 s autour de la position) verrouille la vidéo de la plage **et aussi les événements qu'elle contient** (ceux qui la chevauchent, même en cours), avec leurs images, clips et copie hors site : ils apparaissent alors dans la liste « verrouillés » de la page Événements. « Ne plus conserver » libère la vidéo mais **pas** les événements, dont la vidéo reste protégée ; on les libère un par un depuis la page Événements. Droit requis : administrateur ou droit « export » (jamais pour un « viewer »).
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


## Lot 5c : chronologie complète, extraits, signets, éditeur de zones

### Fait
- **Relecture multi-caméras** : jusqu'à 4 caméras lues en même temps sur UNE horloge commune. La première (★) pilote le temps ; les autres se recalent si elles dérivent de plus de 0,8 s. Une voie sans enregistrement à cet instant est grisée (« Pas d'enregistrement ») sans arrêter les autres. Un trou commun à toutes les voies est franchi tout seul.
- **Chronologie** : zoom 1 min / 5 min / 15 min / 1 h / 6 h / jour (boutons, molette, pincement). Zoomé, un glissement du doigt fait défiler le temps sous le curseur central ; au niveau « Jour », il déplace le curseur. Un appui sur la chronologie saute à l'instant touché. Segments conservés en orange.
- **Événements sur la chronologie** : couleur et icône par type (mouvement, personne, véhicule, animal, colis), largeur minimale pour rester visibles une fois dézoomé, verrou 🔒 ; un appui sur un marqueur ouvre sa fiche (vignette, durée, confiance) et lance la lecture 3 s avant ; **filtre par type** ; **‹ Événement / Événement ›** (saut d'événement en événement) ; **« Événements seulement »** (la lecture saute les temps morts : 3 s avant, 6 s après chaque événement).
- **Aperçus au survol** (souris) : vignette de l'événement, ou image de l'enregistrement à l'instant survolé (160 px, générée à la demande par FFmpeg depuis les segments, mise en cache sous `ev/tl`, purgée après 1 h).
- **Calendrier** : sélecteur de date, jour précédent / suivant, « Aujourd'hui ». **Vitesses** 0,5× à 16×, **image par image**, −10 s / −1 min / +10 s / +1 min, **Retour au direct**.
- **Instantané** (JPEG pleine résolution à l'instant du curseur), **signets** (nom, liste, suppression des siens), **plage Début / Fin** pour **exporter un extrait** (MP4 sans réencodage, 30 min maximum, 2 exports simultanés par personne, disponible 24 h) et **conserver une plage** contre la purge (6 h maximum).
- **Droits** : lecture = droit « voir » sur la caméra ; instantané, signet, export, conservation = droit « export » (jamais pour un « viewer »). Un export n'est téléchargeable que par son auteur ou un administrateur, tant que le droit d'export existe encore ; chaque instantané, export et conservation est inscrit dans le journal d'audit.
- **Éditeur de zones et de masques** (écran Caméras → « Zones et masques ») : **formes libres** : on pose des points sur une image de la caméra, ils se relient par des lignes et la forme se referme sur le premier point (ou par « Fermer la forme »). On déplace ensuite chaque point (glisser), on en ajoute un (double-touche sur un côté), on en supprime un ; « Ajouter un rectangle » donne un point de départ. Jusqu'à 16 zones et 16 masques, 32 points par forme ; les lignes d'une forme ne peuvent pas se croiser. Zone surveillée = seule cette partie de l'image est analysée ; masque = partie ignorée (voie publique, voisins). **Un masque couvre toujours un peu plus que sa forme (jusqu'à un pixel d'analyse), jamais moins.** La même définition sert à la détection de mouvement, à l'analyse par IA (locale ou 1min.ai) et à la reconnaissance de visages (`core/nvr_core/regions.py`). Les masques sont aussi ceux qui seront appliqués avant tout envoi d'image à un service d'analyse (phase 5). **Ils ne floutent pas l'enregistrement vidéo**, qui reste non réencodé.

### Vérifié
pytest : instantané à un instant donné, sans enregistrement, sans volume, cache d'images, export (durée, codec copié, expiration, purge), plages invalides, volume absent. Pest : plage + événements + signets, droits par rôle sur chaque route, chemins hostiles refusés, export (statut, téléchargement, expiration), conservation sans déverrouiller ce qu'un événement protège. Essai navigateur de bout en bout : zoom, marqueurs, survol, filtres, saut, signet, instantané, export lu par FFprobe, conservation, deux caméras synchronisées.

### Non vérifié (vraies caméras / téléphones)
Pincement à deux doigts sur téléphone ; glisser du temps au doigt sur la chronologie zoomée ; fluidité de 4 voies simultanées sur le téléphone et la VM ; lecture à 16× sur de gros flux 2K ; décalage réel entre caméras (horloges des Tapo non synchronisées : la synchronisation se fait sur l'heure d'enregistrement du serveur, pas sur celle des caméras).

### Limites connues
- Déverrouiller une plage ne libère pas les segments situés dans le voisinage (−70 s / +90 s) d'un événement verrouillé : ils restent protégés par celui-ci.
- La première image des segments d'extrait peut précéder le début demandé de quelques secondes (coupe à l'image clé, sans réencodage).
- Les modes d'enregistrement « sur événement » et « planning » arrivent au lot 5d.


## Lot 5d : enregistrement sur événement et selon un planning (fin de la phase 2)

### Fait
- **Quatre modes par caméra** (écran Caméras) : Arrêté, Continu, **Sur événement**, **Selon un planning**.
- **Sur événement** : la caméra n'écrit rien sur le disque tant qu'il ne se passe rien. Le tampon glissant en mémoire (segments de 2 s, 150 s conservées) fournit l'avant ; à chaque détection, ses fichiers sont **copiés sur le disque** comme de vrais segments de la chronologie, de [début − avant] à [fin + après] (réglages avant/après par caméra, 5 s / 15 s par défaut). Un événement long est copié **au fil de l'eau** (toutes les 5 s) : il est conservé en entier même s'il dépasse la taille du tampon. Vidéo non réencodée (les mêmes fichiers que le tampon). Ces segments suivent la rétention, les droits par caméra, le verrouillage et la purge, et se lisent comme tout enregistrement. Nécessite la détection de mouvement (le serveur refuse le mode sinon, et refuse de couper la détection tant qu'un mode « sur événement » l'utilise).
- **Planning hebdomadaire** : plages (jours de la semaine, début, fin, mode continu ou sur événement), heures locales du serveur (changement d'heure géré), plages traversant minuit (22:00 → 06:00), « 24:00 » en fin de journée, 28 plages au plus, plusieurs plages par jour ; **le continu l'emporte** en cas de chevauchement. Hors plage : rien n'est enregistré. Un planning invalide ou vide n'enregistre jamais rien. Le mode actif est réévalué toutes les 5 s : l'enregistreur continu démarre et s'arrête à l'heure dite, le tampon glissant suit.
- **Éditeur de planning** : jours en boutons L M M J V S D, heures, mode par plage, préréglages (24 h/24 continu, jours ouvrés 8 h–18 h, nuit sur événement).
- **Découpage des mouvements sans fin** (arbre dans le vent, projecteur) : un événement ne dépasse pas 10 minutes ; il est clos avec son clip et un autre s'ouvre aussitôt, sans trou.
- **Correction** : le clip d'un événement issu du seul tampon (détection sans enregistrement) attendait trop peu et pouvait manquer l'« après » ; il attend désormais la fin de la fenêtre.
- État visible : `/rec/status` indique le mode **effectif** de chaque caméra (planning compris) et les compteurs de l'enregistrement sur événement (segments copiés, erreurs).

### Vérifié
pytest : planning (priorité du continu, minuit, changement d'heure, entrées invalides), copie du tampon (avant / pendant / après, idempotence, événement long, reprise pendant l'« après », volume absent, disque plein, erreur de copie signalée), découpage à 10 minutes, et **essai réel FFmpeg + go2rtc** : rien sur le disque avant l'événement, puis de vrais segments H.264 contigus lisibles qui couvrent l'avant et l'après, plus le clip. Pest : validation stricte du planning, détection requise, droits, synchronisation avec fuseau. Essai navigateur : éditeur de planning (saisie, enregistrement, persistance) et, de bout en bout, caméra 2 en « sur événement » (aucune écriture au repos, segments réels dès l'événement, relecture dans le navigateur), puis planning qui démarre et arrête l'enregistrement continu.

### Non vérifié (vraies caméras)
Consommation mémoire du tampon sur 4 caméras en 2K (tmpfs de `/run/nvr-core`, environ 150 s de flux principal par caméra : à surveiller) ; qualité de l'« avant » avec vos Tapo (le tampon démarre au premier événement possible : juste après un redémarrage du service, l'avant peut être plus court) ; passage de minuit et changement d'heure réels.

### Limites connues
- Au tout début d'un événement après un redémarrage, ou si le service de caméras a été arrêté, l'« avant » peut être plus court que demandé.
- Les segments d'un enregistrement sur événement durent 2 s (au lieu d'une minute) : la chronologie les enchaîne sans coupure visible, mais ils sont plus nombreux en base.

## Cadre rouge autour du mouvement (ajout)

* **Cause du cadre invisible** : le trait SVG de la page Événements avait une épaisseur de 0,006 pixel (`vector-effect: non-scaling-stroke` avec une valeur prévue pour un espace normalisé) ; de plus la détection abandonnait souvent le cadre (la différence entre deux images montre l'objet à deux endroits).
* **Détection** : le cadre est la plus grosse zone connexe (zones voisines réunies), plus tout le masque.
* **Dans l'image enregistrée** : l'image est prise une fraction de seconde après la détection, l'objet a pu bouger. Le cadre est donc **recalculé sur l'image elle-même** (comparée à la médiane des ~3 dernières secondes d'analyse, en écartant le « fantôme » d'un objet qui était immobile puis est parti). Sans résultat fiable, l'ancien cadre n'est gardé que si l'image est quasi simultanée (≤ 0,6 s) ; sinon : pas de cadre.
* **Affichage** : cadre rouge superposé (galerie, détail, vignette de la frise, événement sélectionné en relecture). L'**image d'origine n'est jamais modifiée** ; une copie `_b.jpg` avec le cadre incrusté sert aux notifications (`/evenements/ID/annotee`), supprimée avec l'événement.
* **Le cadre est fixe** : calculé une fois pour l'image ; il ne suit pas l'objet dans le clip vidéo (le suivi image par image n'existe pas).
* **Non vérifié sur une vraie caméra** : mes flux de test principal et secondaire ne sont pas synchronisés, donc seule la chaîne est validée (e2e) et le calcul l'est sur des images synthétiques.
