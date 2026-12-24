# Phase 1 — lot 1 : socle de connexion

## Fait
- Comptes locaux : mot de passe **Argon2id**, **TOTP obligatoire** (secret chiffré AES-GCM, anti-rejeu atomique par compteur), session régénérée à la connexion.
- Connexion en deux étapes (mot de passe → code, 5 min max entre les deux), message d'erreur identique que le compte existe ou non, vérification de hachage même sans compte.
- Limites : 5 échecs par compte, 20 par IP (blocage 15 min) en plus du `throttle` de route ; journal d'audit sans secret.
- Contrôle serveur sur chaque route authentifiée : compte relu en base à chaque requête (désactivation = coupure immédiate), session absolue 12 h, `Cache-Control: no-store`, middleware de rôle (`role:admin`) en refus par défaut.
- Ligne de commande (à lancer via `nvr-admin`, jamais en root direct) : `nvr-admin nvr:admin-create <login>` ; `nvr-admin nvr:admin-totp-reset <login>`.
- `/internal/auth/stream` (auth_request de Nginx) reste **403 pour tout le monde** tant que les droits par caméra n'existent pas (lot 2).

## Vérifié
Pest 42 tests ; essai HTTP réel (CSRF réel : POST sans jeton → 419, connexion complète, accès anonyme → 302).

## Non vérifié
Sur la VM : migration, commande `nvr-admin`, cookies via NPM (https), limites de débit avec l'IP réelle transmise par NPM.

## Limite à connaître
Le **fail2ban de la VM ne peut pas bannir les visiteurs du panel** : leurs connexions arrivent toutes de NPM. La protection contre le brute-force est donc applicative (limites ci-dessus). Un bannissement efficace se fait côté NPM/pare-feu amont.

## Lot 2a : caméras, droits, contrôle d'accès aux flux
- Tables `cameras` (identifiants chiffrés, jamais exposés) et `camera_user` (voir / PTZ / export par caméra). `CameraAccess::can()` : refus par défaut, admin = tout, « viewer » = lecture seule quoi que contienne la table.
- `auth_request` réel (`/internal/auth/stream`) : 401 sans session, 403 sans droit, 204 sinon ; refuse une origine différente du domaine du panel (WebSocket inter-sites) ; audit des refus.
- Nginx : le nom du flux vient d'une variable unique `$nvr_stream_src` (premier `src=camN_main|sub` valide), utilisée à la fois pour l'autorisation ET pour l'appel à go2rtc.

## Vérifié (Nginx + PHP-FPM + go2rtc + fausse caméra réels, essai manuel, non automatisé)
anonyme 401 ; viewer sans droit 403 ; admin 101 (WebSocket) ; origine étrangère 403 ; caméra inexistante 403 ; `src` invalide 404 ; `src` doublé : l'autorisation et le proxy portent sur le même flux.
Cet essai a révélé deux défauts avant livraison : le nom du flux n'arrivait pas à la sous-requête d'autorisation (tout refusé, y compris l'admin), puis un écart possible entre le flux autorisé et le flux servi avec deux paramètres `src`.

## Lot 2b : découverte et ajout des caméras

### Fait
- `nvr-core` (Python) : WS-Discovery ONVIF, balayage TCP 554/2020 limité aux sous-réseaux privés autorisés par l'admin (revalidés dans le service, 4096 adresses max par recherche), MAC par la table ARP, sonde RTSP DESCRIBE (Digest) et ONVIF GetDeviceInformation (WS-Security). **Une seule tentative** par chemin et avec les seuls identifiants saisis : aucun essai de mots de passe. XML hostile (entités, DTD) ignoré (defusedxml).
- Synchronisation go2rtc : les flux sont créés à chaud via le socket Unix ; go2rtc est lancé avec une configuration **en ligne** donc il ne peut écrire aucun identifiant dans un fichier (testé). go2rtc refuse déjà les sources `exec:` par l'API ; on n'accepte de toute façon que `rtsp://` + IP privée.
- Laravel (admin seulement) : recherche, liste IP / MAC / modèle / « déjà ajoutée » / « adresse modifiée », identifiants communs, détection des flux, aperçu, ajout en lot et manuel, suppression, mise à jour d'adresse. Synchronisation immédiate + `nvr:sync-cameras` chaque minute (survit aux redémarrages de go2rtc).
- Suivi d'adresse : détecté par MAC lors d'une recherche, appliqué **sur confirmation** de l'admin (pas de mise à jour automatique silencieuse).

### Vérifié
pytest 61 (dont go2rtc réel : ajout / modification / suppression / redémarrage / aucun identifiant sur disque / sources dangereuses refusées / instantané depuis une fausse caméra) ; Pest 77 (droits admin, validation, chiffrement, journal sans secret).

### Non vérifié (à tester avec vos caméras)
Réponses réelles des Tapo (WS-Discovery, chemins `stream1`/`stream2`, Digest RTSP, ONVIF port 2020 avec le compte caméra), multicast dans le conteneur, rendu mobile de la page, unité `nvr-core` sous durcissement systemd.

## Lot 3 : direct (grille, lecteur WebRTC → MSE, dispositions)

### Fait
- Page d'accueil = **Direct** : grille de 1, 4, 6, 9 ou 16 cases avec pagination, flux **secondaire en grille**, **principal** en plein écran et quand une seule case est affichée, état de chaque caméra (Connexion / Direct / Direct (MSE) / Hors ligne).
- Lecteur maison (`public/js/player.js`, API navigateur standard, aucun codec ni serveur de flux écrit par nous) : **WebRTC d'abord** (média direct vers `IP:8555`), **repli automatique en MSE sur 443** après 5 s (puis WebRTC suspendu 5 min), reconnexion progressive, détection d'un flux figé, arrêt des flux quand l'onglet est caché.
- Dispositions enregistrées **par utilisateur** (nom, taille, ordre), réorganisation en touchant deux cases (ou glisser-déposer au bureau), limite de 20, caméras sans droit retirées à chaque lecture.
- `window.NvrLive.highlight(id)` : mise en évidence de la case d'une caméra (sera appelée par les événements de la phase 2).
- Contrôle d'origine du WebSocket : l'origine doit être l'hôte demandé ou le domaine configuré.

### Vérifié (navigateur Chromium réel, Nginx + PHP-FPM + go2rtc + fausse caméra H.264 : `tools/e2e/run.sh`)
WebRTC : image décodée, flux 640 px en grille ; repli MSE : image décodée ; plein écran : flux 1280 px ; une case = principal ; permutation, enregistrement et rechargement d'une disposition ; pagination ; mise en évidence ; un « viewer » sans droit n'obtient ni liste ni WebSocket. Pest : 85 tests.

### Non vérifié (à tester chez vous)
WebRTC réel depuis un téléphone sur le Wi-Fi / sous Tailscale vers `IP:8555` ; repli MSE depuis Internet (4G sans Tailscale) via NPM ; flux H.264 réel de la Tapo ; latence ; Safari/iOS (ManagedMediaSource, jamais essayé) ; glisser-déposer tactile (seule la permutation par toucher est testée).

### Notes de sécurité découvertes
go2rtc crée un flux **à la volée** pour toute valeur `src` qui n'est pas un nom connu (SSRF possible). Nginx ne lui transmet donc que le nom `camN_(main|sub)` validé et autorisé (variable unique) ; ne jamais élargir cette liste blanche.

## Lot 4a : PTZ (pilotage, positions nommées, position de repos)

### Fait
- `nvr-core` : client ONVIF PTZ (GetCapabilities, GetProfiles, GetNodes, ContinuousMove, Stop, presets, home). Les capacités sont **lues sur la caméra** (pan/tilt, zoom, nombre de positions, home) ; l'interface masque ce qui n'est pas pris en charge et le service refuse (409) ce que la caméra ne sait pas faire. Mouvements **bornés dans le temps** (1 s, renouvelés par le joystick) : si le navigateur disparaît, la caméra s'arrête seule. Aucune URL annoncée par la caméra n'est suivie vers un autre hôte.
- Laravel : droit **PTZ par caméra** vérifié côté serveur à chaque commande (un « viewer » n'a jamais ce droit), 16 positions maximum par caméra, vignette (instantané du flux secondaire), journal d'audit, vignettes servies uniquement avec le droit de voir, sans cache.
- Interface (plein écran) : joystick tactile (événements pointeur : tactile et souris), zoom maintenu, liste de positions avec vignette, mémorisation avec saisie dans la page, position de repos (★, une seule par caméra), suppression.

### Vérifié
pytest 87 (dont API PTZ complète contre une caméra ONVIF simulée qui contrôle WS-Security) ; Pest 96 ; **essai navigateur de bout en bout** avec le vrai `nvr-core` et une caméra ONVIF simulée sur une adresse privée : joystick → ContinuousMove (pan 0,9 / tilt 0,4), relâcher → Stop, zoom maintenu, position mémorisée avec vignette, GotoPreset, position de repos, suppression, droits (viewer : 403), aucune requête en erreur. Cet essai a trouvé deux défauts avant livraison : l'arrêt du joystick échouait (corps JSON `[]` refusé) et `prompt()` fermait la vue plein écran.

### Non vérifié (vraie Tapo)
Quelles opérations ONVIF PTZ votre modèle accepte réellement (GetNodes, ContinuousMove, presets, home) ; vitesses et sens du joystick ; ressenti tactile sur téléphone ; limite réelle de positions de la caméra.

### Reste pour la phase 1 (lot 4b)
Position de repos appliquée automatiquement, patrouilles (suite de positions, durée, vitesse, plages horaires, plusieurs par caméra), suspension par commande manuelle puis reprise après délai, appel d'une position par un événement.

## Lot 4b : patrouilles, position de repos, appel par événement

### Fait
- **Patrouilles** : suite de positions (1 à 16 étapes), pause par étape (3 s à 1 h), vitesse (si la caméra l'accepte), plages horaires en **heure locale** (Europe/Paris, réglable `NVR_TIMEZONE`) avec plages de nuit à cheval sur minuit, **plusieurs patrouilles par caméra** (8 au plus ; la première, par identifiant, dont une plage est ouverte est active), activation/désactivation, modification, suppression.
- **Exécution par `nvr-core`** (boucle d'une seconde) à partir d'un plan envoyé par Laravel à chaque changement et chaque minute. Les patrouilles survivent donc aux redémarrages (≤ 1 min pour se recharger).
- **Prise en main** : toute commande manuelle (joystick, position, mémorisation) **suspend** la patrouille de cette caméra ; elle reprend `resume_s` secondes après la dernière commande (60 s par défaut, 10 s–1 h réglable).
- **Position de repos** (★) : rejointe à la fin d'une plage et, si activé, après `rest_after_s` d'inactivité (une seule fois par prise en main).
- **Appel par événement** : `POST /ptz/<id>/event {token, hold_s}` côté `nvr-core` appelle une position et garde la main `hold_s` secondes (branché sur les événements de la phase 2).
- Une caméra qui ne répond plus : l'état passe à « Erreur caméra », nouvel essai espacé de 10 s (pas de boucle serrée).
- Vitesse refusée par la caméra : on continue sans (comme pour la durée du mouvement continu).

### Vérifié
pytest 108 (horloge simulée : bornes des plages, minuit, changement d'heure, suspension/reprise, repos, erreurs, chevauchements) ; Pest 119 ; **essai navigateur de bout en bout avec le vrai `nvr-core`** : patrouille créée dans l'interface, positions alternées automatiquement, suspension par le joystick puis reprise 10 s après, désactivation, suppression. Défauts trouvés par cet essai : un bloc HTML manquant cassait tout le script (désormais un test vérifie que chaque élément manipulé existe), et des processus de test oubliés faussaient les mesures (script corrigé).

### Non vérifié (vraie Tapo)
Déplacement réel d'une position à l'autre (durée du trajet : 4 s supposées avant de compter la pause), acceptation de la vitesse, comportement du balayage sur 8 positions maximum, plages horaires sur plusieurs jours.
