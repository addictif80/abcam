# Lumière et sirène des caméras Tapo

> État : code et tests écrits ; **jamais essayé sur une vraie caméra** (aucune caméra Tapo dans l'environnement de développement). Les réponses de la caméra sont simulées.

## Pourquoi pas ONVIF
Le diagnostic de votre caméra n'annonce en ONVIF que les services « média » et « PTZ » : ni relais, ni éclairage. L'application Tapo utilise le **protocole local propre à Tapo** (HTTPS sur le port 443 de la caméra, même compte caméra), non documenté officiellement.

## Comment
* Bibliothèque communautaire **`pytapo` 3.4.46** (MIT), version figée dans `core/pyproject.toml`, installée dans le venv de `nvr-core` seulement. Elle dépend de `python-kasa` (**GPL-3.0**) : sans conséquence pour un usage personnel sans redistribution, à savoir si vous publiez un jour une image/archive contenant les dépendances.
* Sonde des capacités (mise en cache 10 min) : lumière blanche (état forcé), projecteur, veilleuse, sirène. **Rien n'est affiché tant que la caméra n'a pas confirmé la fonction.**
* Droit « piloter » (`ptz`) sur la caméra, vérifié côté serveur ; jamais pour un « viewer ». Bouton **Lumière** (durée d'extinction automatique 1 à 15 min, 2 par défaut) et **Sirène** (15 s, confirmation). Chaque commande est dans le journal d'audit (`light_on`, `light_off`, `siren_on`, `*_failed`).
* **Extinction automatique garantie** côté service (trois essais), même si la page est fermée. Durées plafonnées (lumière 15 min, sirène 60 s).
* La lumière change l'image : la détection de mouvement fait une pause (comme pour un mouvement PTZ).
* Erreurs réduites à un code court (identifiants, réseau, délai, non pris en charge) : jamais le texte de la bibliothèque.

## À tester chez vous
1. `sudo /opt/nvr/venv/bin/python -m nvr_core.diag 192.168.1.118 --light` : sonde en **lecture seule** ; collez-moi le résultat (sans mot de passe). C'est ce qui dira si votre modèle expose la lumière et la sirène.
2. Direct → plein écran sur la caméra : les boutons doivent apparaître seulement si la sonde les confirme. Allumez, vérifiez l'extinction automatique, essayez la sirène.
3. Si « identifiants refusés » : le pilotage Tapo exige parfois le compte caméra créé dans l'application (celui déjà utilisé pour le RTSP) ; un micrologiciel récent peut demander une autre authentification.

## Limites
* Protocole non officiel : une mise à jour du micrologiciel peut casser la fonction (la bibliothèque suit en général sous quelques semaines).
* L'état « allumée » n'est relu que pour la lumière blanche ; pour le projecteur et la veilleuse l'état affiché est celui de la dernière commande.
* Pas encore : lumière automatique sur détection (non demandée).
