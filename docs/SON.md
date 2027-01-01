# Son des caméras

## En direct : écouter une caméra
- Le son est **coupé par défaut** (les navigateurs l'exigent, et c'est plus respectueux). Un **bouton haut-parleur** apparaît sur la case (ou dans la barre du plein écran) **uniquement si la caméra envoie du son**.
- **Un seul son à la fois** dans la grille : activer une case coupe les autres. Revenir à la grille ou changer de page recoupe le son.
- Aucun réglage n'est nécessaire côté panneau : la case « Enregistrer le son » de l'écran Caméras ne concerne **que l'enregistrement**.
- Il faut que le **micro de la caméra soit activé** (dans l'application Tapo : réglages de la caméra → son / micro). Sinon le flux n'a pas de son et le bouton n'apparaît pas.

| Chemin de lecture | Son |
|---|---|
| WebRTC (direct, faible latence) | le son de la caméra tel quel (G.711, demandé en premier : aucune conversion) |
| MSE (WebSocket) et flux HTTP (réseau sans WebSocket) | converti en **AAC** par go2rtc (FFmpeg, seulement tant que quelqu'un écoute) |

## En relecture
- Le son n'existe que si la caméra l'a **enregistré** : case **« Enregistrer le son »** de l'écran Caméras (désactivée par défaut). Les anciens enregistrements restent sans son.
- Le bouton haut-parleur de chaque voie n'apparaît que lorsque le **segment affiché** contient du son. En lecture multi-caméras, un seul son à la fois.
- Le son est enregistré en **AAC** (converti depuis le G.711 de la caméra), y compris pour l'enregistrement « sur événement » (tampon glissant) et pour les clips d'événement, qui le conservent.
- À vitesse élevée (au-delà d'environ ×2) le son devient inaudible ou haché : c'est la lecture accélérée du navigateur.

## Vie privée : à lire avant d'enregistrer le son
Enregistrer le son est **plus sensible que l'image** : on peut capter des **conversations** (domicile, voisins, passants). En France, la captation de paroles privées sans consentement est une infraction, et le RGPD s'applique
dès que des personnes sont identifiables. **Gardez l'enregistrement du son désactivé** sauf besoin précis (par exemple l'intérieur d'un local à vous, avec information des personnes), et jamais pour un **logement loué** ou un espace
partagé. Écouter en direct n'enregistre rien. Voir `docs/RGPD.md`.

## Ce qui a été éprouvé, et ce qu'il vous reste à tester
Éprouvé avec de vraies caméras simulées (G.711 comme une Tapo), le vrai go2rtc et un vrai navigateur : son WebRTC (niveau mesuré), MSE et flux HTTP (octets audio décodés), un seul son à la fois, plein écran,
tampon d'événement avec et sans son, relecture avec et sans bouton selon le segment.
**À tester par vous** : vos vraies Tapo (le micro est-il activé ? le son passe-t-il en direct et en relecture ?), les téléphones (iPhone : lecture du son dans le navigateur), et le niveau sonore réel.

## Parler à une caméra (interphone) : pas possible ici
L'application Tapo permet de parler dans le haut-parleur de la caméra. Ce n'est **pas** dans le panneau, et ce n'est pas réalisable proprement avec vos caméras :

- **Voie standard (RTSP / ONVIF « canal retour »)** : la caméra doit l'annoncer. **Vérifié sur votre caméra 192.168.1.118 : elle ne l'annonce pas** (ni sur `stream1`, ni sur `stream2` : seulement son micro en G.711).
- **Voie propriétaire Tapo** : c'est alors la seule, et elle exige le mot de passe de votre compte TP-Link. **Vos deux caméras refusent déjà ce protocole** (« Invalid authentication data », avec suspension d'environ 30 minutes de leur accès local à chaque essai raté).
  Je ne la tente donc pas.

**En pratique** : continuez à utiliser l'application Tapo pour parler (les deux fonctionnent en même temps, le panneau ne la gêne pas). Le panneau sert à écouter, voir et relire.

Pour vérifier une autre caméra (sans aucun risque : deux demandes RTSP, aucun protocole Tapo, aucun essai de mot de passe) :
```bash
/opt/nvr/venv/bin/python -m nvr_core.diag <IP de la caméra> --backchannel
```
Si un jour une caméra annonce un canal retour, l'interphone devient possible (appui long pour parler, réservé aux utilisateurs qui peuvent piloter la caméra, un seul à la fois, durée limitée, inscrit au journal d'audit, jamais enregistré).
