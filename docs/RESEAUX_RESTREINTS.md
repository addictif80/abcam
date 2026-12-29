# Réseaux qui bloquent les WebSocket (logement loué, entreprise, proxy filtrant)

Le direct s'affiche **même quand les WebSocket sont bloquées** sur le réseau où vous vous trouvez. Rien à régler : le lecteur le constate et change de chemin tout seul.

## Comment ça marche

Le lecteur essaie d'abord la voie normale (WebSocket vers `/_s/ws`). **Si la WebSocket ne s'ouvre pas en 5 secondes** (refus, coupure ou paquets jetés en silence), il le mémorise pour **10 minutes** sur cet appareil (`sessionStorage`) et enchaîne :

| Ordre | Chemin | Ce qu'il faut sur le réseau | Qualité |
|---|---|---|---|
| 1 | **WebRTC, signalisation par HTTP** : l'offre part en `POST /_s/webrtc`, la réponse revient dans le corps (norme WHEP) | HTTPS 443 **et** le port média **8555** (UDP ou TCP) joignable depuis où vous êtes (réseau local, Tailscale) | faible latence (< 1 s) |
| 2 | **Flux HTTP continu** : MP4 fragmenté lu par `fetch` sur `GET /_s/mp4` et injecté dans MSE | **HTTPS 443 seulement** | quelques secondes de latence |

Si WebRTC est déjà mis de côté sur l'appareil (port 8555 inaccessible), on passe directement au chemin 2. Dans les deux cas, **les mêmes contrôles d'accès** s'appliquent qu'avec la WebSocket
(connexion valide, droit « voir » sur la caméra, origine du site, caméra choisie par l'application : jamais un nom venu du navigateur).

Le bouton **Diagnostic** du direct indique le mode de chaque caméra et la raison (« WebSocket bloquée sur ce réseau : lecture HTTP »).

## Limites à connaître

- **iPhone / iPad** : le chemin 2 utilise MSE ; il faut **iOS 17.1 ou plus** (Safari 17.1 introduit `ManagedMediaSource`). Avant, seul le chemin 1 (WebRTC) est possible.
- Le chemin 2 est un flux continu **non adaptatif** : sur une connexion lente, préférez le flux secondaire (déjà utilisé en grille). Le lecteur relance tout seul si le flux se fige.
- Un réseau qui bloque **toute** connexion longue (délai de réponse limité, proxy qui coupe les réponses en cours) peut couper le flux : le lecteur relance en boucle avec une attente croissante. Dans ce cas seule une exception chez le fournisseur du réseau, ou un VPN (Tailscale), aide.
- **Nginx Proxy Manager** : l'option « Websockets Support » reste conseillée (chemin normal, plus rapide), mais n'est plus indispensable.
- Les pages du panneau elles-mêmes n'utilisent aucune WebSocket.

## Ce qui a été éprouvé, et ce qu'il vous reste à tester

Éprouvé dans un vrai navigateur, sur la pile complète (Nginx + go2rtc + fausses caméras) : WebSocket refusée + WebRTC possible → image par signalisation HTTP ; WebSocket refusée sans WebRTC → image par le flux HTTP ;
WebSocket « silencieuse » (jamais ouverte) → image après 5 s ; la lecture avance ; aucune erreur JavaScript ; droits, en-têtes forgés, origine étrangère et paramètres piégés refusés sur `/_s/mp4`. Parcours normal avec WebSocket inchangé.

**À tester par vous**, sur le vrai réseau du logement : quel chemin est choisi (Diagnostic), la fluidité du flux HTTP sur ce lien, et la lecture sur **votre téléphone** (iOS ≥ 17.1 pour le chemin 2).
Je n'ai pas pu simuler un vrai pare-feu : le blocage a été reproduit dans le navigateur (WebSocket qui échoue ou qui ne répond jamais), pas au niveau du réseau.
