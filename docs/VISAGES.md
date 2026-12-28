# Reconnaissance de visages (locale)

**Désactivée par défaut.** Elle fonctionne entièrement sur la VM : aucune image, aucune empreinte ne part vers 1min.ai ni ailleurs (le seul envoi hors machine est la copie de sauvegarde, chiffrée,
si vous l'avez activée). Elle remplace la règle initiale « aucune reconnaissance faciale » à la demande expresse du propriétaire, avec les garde-fous ci-dessous.

## Ce que ça fait
1. À chaque événement de mouvement d'une caméra **activée**, nvr-core analyse jusqu'à 3 images (à +0,5 s, +2,5 s et +4,5 s) : détecteur **YuNet** puis **SFace** (empreinte de 128 nombres).
2. Chaque visage est **regroupé** avec les visages semblables : une *personne*. Elle reste **anonyme** tant que vous ne l'avez pas nommée.
3. Dans **Personnes** (menu Administration), vous nommez, fusionnez (« c'est la même personne »), retirez une image qui n'est pas la bonne, ou effacez une personne.
4. Quand une personne **nommée** est reconnue, la notification indique son nom et son numéro de passage du jour :
   « Entrée — Marie — 3e passage aujourd'hui » (et « 1 visage inconnu » si un autre visage est présent). Une préférence par utilisateur remplace le nom par « Une personne connue » (écran de verrouillage).
5. Les événements affichent les noms des personnes nommées ; la page Personnes donne les compteurs (aujourd'hui, au total) et le lien vers la dernière détection.

## Garde-fous
- **Activation en deux temps** (super-administrateur, connexion récente) : interrupteur général, puis chaque caméra avec l'accusé de lecture de l'avertissement (données biométriques, usage domestique, personnes informées).
- **Masques de confidentialité** : les zones masquées (voie publique, voisins…) sont noircies **avant** toute analyse. Les zones de détection sont respectées.
- **Jamais sans événement** : pas d'analyse en continu, seulement sur les mouvements.
- **Conservation** : les personnes **jamais nommées** sont supprimées (empreintes, vignettes, passages) au bout de **7 jours** (réglable de 1 à 30). Les passages de plus d'un an sont supprimés. La suppression ne dépend pas de
  l'interrupteur : couper la fonction ne fige pas les données. « Tout effacer » (super-administrateur) efface tout, nommés compris ; la désactivation peut aussi tout effacer.
- **Nom annoncé seulement si c'est sûr** : une personne nommée n'est reconnue que sur une forte ressemblance **et** sans ambiguïté avec une autre ; sinon le visage reste anonyme (vous pouvez fusionner). Les erreurs possibles
  vont dans le sens « visage non reconnu », pas « mauvais nom ».
- **Limites de la technique** : elle est probabiliste. Mauvaise lumière, visage de profil, casquette ou lunettes la dégradent ; deux personnes qui se ressemblent beaucoup (frères, jumeaux) peuvent être confondues.
  **Ne l'utilisez jamais comme moyen de contrôle d'accès ni comme preuve.**
- **Droits** : consultation, noms, fusion, effacement = administrateurs ; réglages et « tout effacer » = super-administrateur. Les vignettes sont servies uniquement après contrôle des droits (jamais d'URL publique) ;
  aucune empreinte ne figure dans les réponses de l'application. Les noms des personnes nommées apparaissent dans les événements visibles par les utilisateurs de la caméra concernée.
- **Journal d'audit** : activation, caméras, noms, fusions, séparations, effacements.
- **Sauvegarde** : la base exportée contient les empreintes ; elle est **chiffrée avant envoi** (voir SAUVEGARDE.md). Effacer une personne ne supprime pas les copies déjà envoyées hors site : supprimez-les à destination.

## Cadre juridique (à lire)
Un visage utilisé pour identifier une personne est une **donnée biométrique** (RGPD, art. 9) : le traitement est en principe interdit, sauf exceptions. L'**exemption domestique** (art. 2) peut s'appliquer à un usage
strictement personnel dans votre domicile, **pas** si une caméra filme la voie publique, un voisin, ou des salariés. Informez les personnes concernées (affichage, proches, visiteurs), limitez aux caméras
intérieures ou à votre terrain, utilisez les masques. En cas de doute (copropriété, location, activité professionnelle), demandez conseil avant d'activer. Ce document n'est pas un avis juridique.

## Installation et exploitation
- `install.sh` installe OpenCV (paquet Python `opencv-python-headless`) et télécharge deux modèles dans `/opt/nvr/models` après **vérification de leur somme de contrôle SHA-256** (versions figées ; sources : OpenCV Zoo,
  YuNet sous licence MIT, SFace sous licence Apache 2.0). Sans réseau ou si la somme diffère, la fonction reste simplement indisponible (rien d'autre n'est affecté).
- Coût : environ 20 à 60 ms par image sur un processeur courant, seulement lors des événements.
- Diagnostic : `curl --unix-socket /run/nvr-core/core.sock http://x/faces/status` (moteur, file, nombre d'images analysées, erreurs).

## Réglages de reconnaissance (dans `core/nvr_core/faces.py`)
| Constante | Valeur | Rôle |
|---|---|---|
| `SIM_SAME` | 0,40 | ressemblance pour regrouper deux visages anonymes |
| `SIM_NAMED` | 0,45 | ressemblance exigée pour annoncer un nom |
| `MARGIN_NAMED` | 0,05 | écart exigé avec la personne suivante la plus proche |
| `MIN_FACE_PX` | 56 | plus petit côté d'un visage exploitable |
| `MAX_SAMPLES` | 12 | images conservées par personne |

## Ce qui a été éprouvé, et ce qu'il vous reste à tester
Éprouvé : regroupement, noms, refus des ambiguïtés, comptage par jour local, conservation, fusion, séparation, effacement, masques, notifications, droits (tests automatiques) ; chaîne complète avec une vraie caméra simulée
montrant un visage (détection, vignette, nom, reconnaissance à l'événement suivant, fusion, effacement) dans un vrai navigateur.
**À tester par vous** : la qualité de reconnaissance sur VOS caméras (distance, angle, nuit/infrarouge), la pertinence des seuils pour vos proches, le texte des notifications sur vos téléphones, et le seuil de 7 jours.
