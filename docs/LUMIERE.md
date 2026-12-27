# Lumière et sirène des caméras Tapo

> **État : NON FONCTIONNEL sur vos caméras, désactivé.** Essayé sur deux caméras du même modèle (192.168.1.118 et 192.168.1.29) : le protocole local de Tapo refuse le compte caméra **et** « admin » + mot de passe TP-Link (`Invalid authentication data`). Le code reste en place mais inactif : la case « Lumière et sirène (Tapo) » est décochée par défaut et la bibliothèque `pytapo` n'est plus installée par défaut (extra optionnel `tapo`, `pip install /opt/nvr/src/core[tapo]`, GPL-3.0 via `python-kasa`).
>
> **Ne retentez pas le diagnostic** sans fait nouveau : chaque refus peut suspendre la caméra ~30 min. Pistes non testées : activer « Compatibilité tierce » / Tapo Lab dans l'application, vérifier que le compte TP-Link n'a pas la double authentification, ou un micrologiciel différent. En attendant, la lumière reste pilotable depuis l'application Tapo.

## Pourquoi pas ONVIF
Le diagnostic de votre caméra n'annonce en ONVIF que les services « média » et « PTZ » : ni relais, ni éclairage. L'application Tapo utilise le **protocole local propre à Tapo** (HTTPS sur le port 443 de la caméra, même compte caméra), non documenté officiellement.

## Comment
* Bibliothèque communautaire **`pytapo` 3.4.46** (MIT), version figée dans `core/pyproject.toml`, installée dans le venv de `nvr-core` seulement. Elle dépend de `python-kasa` (**GPL-3.0**) : sans conséquence pour un usage personnel sans redistribution, à savoir si vous publiez un jour une image/archive contenant les dépendances.
* Sonde des capacités (mise en cache 10 min) : lumière blanche (état forcé), projecteur, veilleuse, sirène. **Rien n'est affiché tant que la caméra n'a pas confirmé la fonction.**
* Droit « piloter » (`ptz`) sur la caméra, vérifié côté serveur ; jamais pour un « viewer ». Bouton **Lumière** (durée d'extinction automatique 1 à 15 min, 2 par défaut) et **Sirène** (15 s, confirmation). Chaque commande est dans le journal d'audit (`light_on`, `light_off`, `siren_on`, `*_failed`).
* **Extinction automatique garantie** côté service (trois essais), même si la page est fermée. Durées plafonnées (lumière 15 min, sirène 60 s).
* La lumière change l'image : la détection de mouvement fait une pause (comme pour un mouvement PTZ).
* Erreurs réduites à un code court (identifiants, réseau, délai, non pris en charge) : jamais le texte de la bibliothèque.

## Protection contre le blocage de la caméra (important)
Les caméras Tapo **suspendent l'accès local** après quelques identifiants refusés (« Temporary Suspension: Try again in … seconds », environ 30 minutes), ce qui peut aussi gêner l'application Tapo. Pour ne jamais en arriver là :
* **Désactivé par défaut, par caméra** (case « Lumière et sirène (Tapo) » dans l'écran Caméras, administrateurs) : tant qu'elle est décochée, le panneau n'adresse **aucune** requête Tapo à la caméra.
* **Une seule tentative de connexion** par opération (pas de nouvelle tentative automatique de la bibliothèque).
* **Identifiants refusés → une heure sans réessayer** ; suspension annoncée par la caméra → 30 minutes ; réseau / délai → 5 minutes. Les commandes sont refusées pendant la pause, sans toucher la caméra.
* Le diagnostic `--light` doit être lancé **une seule fois** ; en cas de refus, attendez la fin de la suspension avant de recommencer.

## Authentification
Essai 1 : compte caméra (celui de l'application). Beaucoup de micrologiciels exigent à la place l'utilisateur `admin` avec le **mot de passe du compte TP-Link (cloud)**. Ce secret donne accès à tout le compte Tapo : il n'est **pas** enregistré par le panneau à ce stade (décision en attente).

## À tester chez vous
1. Mettre d'abord à jour le venv (`cd /root/abcam && git pull && NVR_REF=claude/inspiring-cerf-nyui6c ./install.sh`) : `python -m nvr_core.diag` utilise la copie INSTALLÉE du code, pas celle du dépôt. Puis, **après la fin de toute suspension** : `/opt/nvr/venv/bin/python -m nvr_core.diag 192.168.1.118 --light` : sonde en **lecture seule** ; collez-moi le résultat (sans mot de passe). C'est ce qui dira si votre modèle expose la lumière et la sirène.
2. Direct → plein écran sur la caméra : les boutons doivent apparaître seulement si la sonde les confirme. Allumez, vérifiez l'extinction automatique, essayez la sirène.
3. Si « identifiants refusés » : le pilotage Tapo exige parfois le compte caméra créé dans l'application (celui déjà utilisé pour le RTSP) ; un micrologiciel récent peut demander une autre authentification.

## Limites
* Protocole non officiel : une mise à jour du micrologiciel peut casser la fonction (la bibliothèque suit en général sous quelques semaines).
* L'état « allumée » n'est relu que pour la lumière blanche ; pour le projecteur et la veilleuse l'état affiché est celui de la dernière commande.
* Pas encore : lumière automatique sur détection (non demandée).
