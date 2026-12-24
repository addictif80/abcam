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
