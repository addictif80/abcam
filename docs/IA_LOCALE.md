# IA locale (détection d'objets sur la machine)

Le NVR peut analyser les mouvements **sans rien envoyer à un tiers** : un modèle de détection d'objets tourne sur la machine. C'est l'alternative à 1min.ai ; les deux fournisseurs sont interchangeables
(**Administration → Analyse par IA → « Qui analyse les images ? »**).

## Ce que c'est

- **YOLOX** (Megvii, licence **Apache-2.0**), au format ONNX, exécuté par **OpenCV**, déjà installé pour la reconnaissance de visages : aucun paquet de plus.
- Deux tailles, téléchargées par `install.sh` dans `/opt/nvr/models` avec une **somme de contrôle SHA-256 figée** (un fichier modifié ou tronqué n'est jamais chargé) :

| Modèle | Fichier | Taille | Durée par image (4 cœurs, mesurée) | À choisir si |
|---|---|---|---|---|
| `yolox_s` (défaut) | 36 Mo | 640 × 640 | 140 à 370 ms | vous voulez la meilleure précision (personnes éloignées, nuit) |
| `yolox_tiny` | 20 Mo | 416 × 416 | 40 à 90 ms | la machine est modeste ou vous avez beaucoup de caméras |

L'analyse n'a lieu que **lorsqu'un mouvement est détecté** (1 à 3 images par événement). Elle utilise 2 cœurs au plus, pour ne jamais gêner l'enregistrement.

## Ce qu'elle reconnaît, et ce qu'elle ne fait pas

- **Personne**, **véhicule** (voiture, camion, bus, moto, vélo) et **animal** (chien, chat, oiseau, cheval, etc.), avec leur **position exacte** dans l'image.
- **Pas de colis** : cette catégorie n'existe pas dans le modèle (elle reste « non » avec ce fournisseur). Pour les colis, il faut le service 1min.ai.
- **Pas de description libre** : le texte est fabriqué à partir de comptes (« Détecté : 2 personnes, 1 voiture. »). Aucune identification d'une personne, aucun texte lu dans l'image.
- C'est une reconnaissance **d'apparence** : un mannequin, une affiche ou un reflet peut passer pour une personne ; un animal très lointain peut échapper.

## Réglages

- **Seuil de confiance** (20 à 90 %, 45 par défaut) : plus il est haut, moins il y a de fausses alertes, mais plus on risque de manquer quelqu'un. Le **réglage automatique** de la sensibilité (verdicts de l'IA sur les mouvements) fonctionne comme avec 1min.ai.
- **Quota par jour** : 0 (illimité) convient, puisque rien ne coûte. **Délai minimal par caméra** : 30 s par défaut ; on peut descendre à 5 s.
- **Masques de confidentialité et zones surveillées** : appliqués **avant** l'analyse, comme avec le service tiers (une zone masquée est noire pour le modèle).
- Pas de case « je comprends que des images partent chez un tiers » : rien ne part. Elle réapparaît seulement si vous repassez sur 1min.ai.

## Bascule entre les deux fournisseurs

- Local → 1min.ai : les caméras activées « en local » **n'envoient rien** tant que vous n'avez pas coché, caméra par caméra, la reconnaissance de l'envoi à un tiers (l'écran le signale). C'est vérifié par un test.
- 1min.ai → local : la reconnaissance déjà donnée est conservée pour un éventuel retour.
- Si le fichier du modèle manque ou est altéré : l'événement est **quand même enregistré et notifié** (l'IA n'en dépend jamais) ; l'écran indique « modèle absent, altéré ou illisible » et l'analyse se met en pause une heure ; `./install.sh` le retélécharge et le vérifie.

## Mise en place

1. `git pull && ./install.sh` (télécharge et vérifie les modèles).
2. **Administration → Analyse par IA** : « Qui analyse les images ? » → *Un modèle local sur ce serveur* → choisir le modèle → **Tester** (« Modèle local chargé et vérifié… une analyse prend N ms ») → **Enregistrer**.
3. Section **Par caméra** : cocher « Analyser les mouvements de cette caméra avec l'IA », *Enregistrer*. La détection de mouvement de la caméra doit être activée.

## Confidentialité (RGPD)

Aucune image ne quitte la machine : pas de transfert vers un pays tiers, pas de sous-traitant, pas de journal d'envois (le journal des analyses indique **0 octet** envoyé). Cela supprime la partie la plus
sensible de `docs/RGPD.md` (§ 3) pour les caméras qui utilisent ce fournisseur. Les masques de confidentialité restent recommandés pour éviter d'analyser la voie publique ou un voisin.

## Ce qui a été éprouvé, et ce qu'il vous reste à tester

Éprouvé : décodage et dédoublonnage (tests sur des sorties synthétiques), intégrité des fichiers (absent, altéré, un seul octet modifié), détection réelle sur des photos de référence (2 personnes ; 4 personnes et un bus),
masque total = rien reconnu, **aucune connexion réseau pendant l'analyse** (test qui interdit toute connexion), l'événement reste intact si le modèle manque, bascule entre fournisseurs sans envoi non reconnu,
et — dans un vrai navigateur, avec le vrai service et le vrai modèle — un mouvement réel qui devient « Détecté : 2 personnes. » avec 0 octet envoyé.

**À tester par vous**, sur vos caméras : la précision de nuit (infrarouge, noir et blanc), les personnes lointaines (essayez `yolox_s`), les faux positifs (ombres, feuilles, animaux), le seuil qui vous convient,
la charge sur votre machine avec plusieurs caméras, et l'absence de colis (limite du modèle).
