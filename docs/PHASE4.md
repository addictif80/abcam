# Phase 4 : application installable (PWA) et notifications push

## Ce qui est livré

### Application installable
- **Manifeste** (`/manifest.webmanifest`) : nom, mode « standalone », icônes 192 / 512 px, icône « maskable », raccourcis (Direct, Événements, Relecture). Icônes dessinées pour ce projet (caméra stylisée, `tools/make_icons.py`).
- **Android / Chrome** : bouton « 📲 Installer l'application » sur la page *Notifications* (invite d'installation du navigateur). **iOS / iPadOS (16.4 ou plus)** : le push n'existe que pour l'application *ajoutée à l'écran d'accueil* ; la page détecte iPhone / iPad hors application installée et affiche le pas-à-pas (Safari → Partager → *Sur l'écran d'accueil* → ouvrir l'application → Activer), sans proposer un bouton qui ne marcherait pas.
- **Service worker** (`/sw.js`, jamais mis en cache par le navigateur) : notifications push **uniquement**. Il **ne met jamais en cache** vidéo, image, API ni page authentifiée ; seule entrée du cache : une page « hors ligne » générique sans aucune donnée. Les requêtes qui ne sont pas des navigations ne sont pas interceptées. Hors connexion, une navigation affiche cette page générique.

### Notifications Web Push
- **VAPID** : clés créées au premier usage ; clé privée chiffrée (AES-256-GCM) ; seule la clé publique sort du serveur. Contenu **chiffré de bout en bout** (aes128gcm) : le service de notification (Google, Apple, Mozilla, Microsoft) ne voit que des octets chiffrés.
- **Abonnements** : une adresse n'est acceptée que si elle appartient à un **service connu** (FCM, Mozilla, Apple, Microsoft), en HTTPS, sans IP, sans identifiants dans l'URL, port 443 : le serveur POSTe vers cette adresse, ce serait sinon un moyen de viser le réseau interne. Le secret `auth` est chiffré en base ; l'adresse n'est jamais renvoyée au navigateur. 10 appareils par personne.
- **Renouvellement** (`pushsubscriptionchange`) : le service worker se réabonne et prévient le serveur, qui reconnaît l'ancien abonnement par son adresse **et** son secret (preuve de possession), sans session ni cookie. À chaque ouverture, l'application rafraîchit aussi l'enregistrement de l'appareil.
- **Nettoyage** : un service qui répond 404 / 410 supprime l'abonnement tout de suite ; les échecs durables (10), les abonnements expirés et le journal de plus de 7 jours sont purgés chaque nuit.
- **Envoi en file d'attente** (`nvr-queue`) : un service lent ou en panne ne bloque ni la détection ni les autres appareils ; 3 essais (20 s, 120 s) ; refus définitif (clé, requête) sans réessai ; jamais de redirection suivie.
- **Service `nvr-notifier`** : suit les événements détectés (`events`), ne notifie jamais l'historique au premier démarrage ni un événement de plus de 5 minutes, et suit le planning Maison / Absent.

### Préférences (page *Notifications*, par personne)
- Activer / désactiver ; **par caméra et par type** (mouvement, personne, véhicule, animal, colis) ; **heures calmes** (y compris traversant minuit, heure locale) ; **pause temporaire** (1 h, 8 h, jusqu'à demain 7 h, reprendre) ; **bouton de test** ; liste et retrait des appareils ; dernières notifications (« envoyée », « regroupée », « en pause », « heures calmes »).
- **Regroupement anti-rafale** : la première détection part tout de suite et ouvre une fenêtre d'une minute par (personne, caméra) ; les suivantes sont **comptées** puis résumées en **une** notification (« 3 autres détections sur cette caméra ») avec la même étiquette (elle remplace l'alerte précédente).
- Une personne ne reçoit que ce qu'elle a le droit de voir : droit « voir » sur la caméra, compte actif, et pour un compte de l'annuaire, appartenance **relue** (plus de notification dans les 2 minutes qui suivent un retrait d'accès).
- **Image dans la notification** : option désactivée par défaut, avec avertissement (l'image transite par le service de notification de votre téléphone). Elle est référencée par une **URL signée relative, valable 5 minutes, liée à la personne** ; le navigateur la charge sans session, et le serveur revérifie à chaque appel l'accès à la caméra. Jamais mise en cache (`no-store`).
- **Clic** : ouvre la **relecture à l'instant de l'événement** (5 s avant). Sans session, la connexion est demandée puis on revient sur ce lien.

### Modes Maison / Absent
- Bascule dans l'en-tête du direct (administrateurs et utilisateurs ; lecture seule pour les lecteurs) : **Maison**, **Absent**, ou **Automatique** (planning hebdomadaire des plages « Absent », écran *Modes*, heures locales, plages traversant minuit).
- **Profil par caméra et par mode** (écran *Modes*, administrateurs) : enregistrement (arrêté / continu / sur événement), détection, patrouille, notifications ; « comme d'habitude » = le réglage propre de la caméra, **jamais modifié** par un mode. Un profil « sur événement » exige la détection dans ce mode (refusé sinon). Le changement de mode resynchronise `nvr-core` tout de suite.

## Vérifié
- **Service worker** (essai automatique `tools/sw-test/run.js`, 18 vérifications, aussi lancé par Pest) : jamais de `cache.put`, requêtes non-navigation jamais interceptées, hors ligne, push (textes bornés, caractères de contrôle retirés, lien d'un autre site → `/`, image d'un autre site ignorée, push illisible → notification générique exigée par iOS), clic, renouvellement.
- **Envoi réel** (Pest + `tools/push/fake_push.py`) : le message est **déchiffré avec la clé privée de l'abonné** (RFC 8291) et retrouvé à l'identique ; le jeton **VAPID est vérifié** (ES256, signé par notre clé, `aud`, `sub`, `exp`) ; en-têtes TTL / urgence / sujet ; un autre abonné ne peut pas déchiffrer ; 410 → supprimé, 503 → réessayé, 401 → définitif ; certificat du service vérifié par défaut.
- **Pest** : abonnements (liste fermée de services, 22 URL hostiles), renouvellement (secret requis, rejeu refusé, compte désactivé), règles de notification (droits, types, pause, heures calmes sur 6 cas, annuaire, regroupement et résumé, mode Maison / Absent, événements anciens, démarrage, attente de l'image), URL signée (falsifiée, expirée, autre personne, accès retiré, chemins hostiles), préférences, bascule et profils, planning.
- **Essai navigateur de bout en bout** (Chromium réel, vrai service worker, vraie détection, vrai envoi Web Push vers un service simulé) : manifeste et icônes, cache limité à la page hors ligne après avoir parcouru les pages authentifiées, hors ligne, guide iPhone, activation Android, événement réel → envoi chiffré **déchiffré comme le ferait le téléphone** → affiché par le vrai service worker → clic → relecture à l'instant ; connexion puis retour sur le lien ; regroupement (alerte + un résumé) ; pause ; image signée (200 sans session, 403 falsifiée / autre événement / non signée) ; mode Absent coupe enregistrement et notifications, retour à Maison les rétablit ; retrait d'un appareil.

## À tester par vous (non vérifié)
- **Livraison réelle** par Google / Apple / Mozilla sur vos téléphones : le service de notification de Google n'est pas joignable depuis mon environnement, l'abonnement est donc simulé et le service d'envoi remplacé par un faux. Le chiffrement, la signature VAPID et le service worker sont vérifiés ; la remise par le service réel ne l'est pas.
- **iPhone / iPad** : ajout à l'écran d'accueil, activation dans l'application installée, réception (iOS 16.4 minimum). Safari « simple » ne peut pas recevoir de push.
- **Android** : invite d'installation (critères de Chrome), notification avec image, vibration / pastille.
- Délai entre le mouvement et la notification (le service attend jusqu'à 6 s l'image si quelqu'un l'a demandée) ; fiabilité en veille / économie d'énergie.
- Comportement du **planning Maison / Absent** réel (heure d'été, minuit).

## Limites connues
- Le **push n'existe pas hors HTTPS public** : il passe par Nginx Proxy Manager (certificat valide) ; en accès local par IP, le navigateur refuse le service worker.
- Les notifications partent à la **détection** (type « mouvement » tant que la phase 5 n'enrichit pas les événements) : la distinction personne / véhicule / animal / colis viendra avec l'IA.
- Un lien de notification ouvre la relecture ; si l'enregistrement continu n'a pas encore fermé le segment de la minute en cours, l'image apparaît quelques secondes plus tard.
- Pas encore de file d'attente d'e-mails ni de notifications par e-mail (la file existe, l'usage arrivera avec les alertes de maintenance).
