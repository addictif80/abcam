# Protection des données (RGPD)

> Ce document décrit **ce que le NVR traite, où cela va, combien de temps cela reste, et ce que vous devez faire**. Ce n'est pas un avis juridique.
> Le règlement s'applique en principe à la vidéosurveillance ; l'**exemption domestique** (art. 2, § 2, c) peut couvrir un usage strictement personnel dans votre domicile,
> **mais pas** une caméra qui filme la voie publique, un voisin, un espace commun ou des salariés. En cas de doute (copropriété, location, activité professionnelle), demandez conseil.

## 1. Quelles données, pour quoi faire

| Donnée | Finalité | Où elle est | Durée |
|---|---|---|---|
| Vidéo continue ou sur événement | sécurité des biens et des personnes | `/mnt/nvr/rec` sur la VM | **7 jours** (réglable), sauf éléments **verrouillés** |
| Image, vignette, clip de chaque événement | relecture et alertes | `/mnt/nvr/ev` | comme la vidéo ; **verrouillés** conservés |
| Événements (type, caméra, heure, confiance, description) | historique, statistiques, notifications | base MariaDB | alignée sur la rétention |
| Comptes (identifiant, nom, e-mail, rôle) | accès au panneau | base MariaDB (copie des attributs de l'annuaire, **aucun mot de passe d'annuaire**) | tant que le compte existe |
| Appareils de connexion, adresse IP, navigateur | sécurité des comptes | base MariaDB | 90 jours d'inactivité maximum |
| Journal d'audit (qui, quoi, quand, adresse IP) | sécurité, preuve des accès | base MariaDB | 365 jours (voir § 6) |
| Abonnements push (adresse du service de notification du navigateur) | alertes | base MariaDB | jusqu'à désabonnement ou expiration |
| Empreintes de visages **(facultatif, désactivé par défaut)** | nommer les personnes dans les alertes | base MariaDB, vignettes sur `/mnt/nvr/faces` | personnes anonymes : **7 jours** ; nommées : jusqu'à effacement |
| Analyse par IA **(facultative, désactivée par défaut)** | savoir si le mouvement est une personne, un véhicule ou un animal | **modèle local** : sur la machine, rien ne sort ; **1min.ai** : voir § 3 | local : aucune donnée supplémentaire ; 1min.ai : traitement par le tiers (voir ses conditions), journal local 30 jours |
| Sauvegarde hors site **(facultatif)** | survivre au vol ou à l'incendie | partage SMB que vous choisissez, **chiffrée avant l'envoi** | selon votre politique sur ce partage |

## 2. Ce qui reste chez vous

Par défaut **rien ne sort de la machine** : le direct, l'enregistrement, la détection de mouvement, la reconnaissance de visages (si activée) et les statistiques sont locaux.
Les notifications push passent par le service du navigateur du téléphone (Google, Apple ou Mozilla selon l'appareil) : le **contenu est chiffré** de bout en bout (Web Push) ;
une image n'est jointe que si vous l'avez demandée, via une adresse signée de courte durée.

## 3. Analyse par IA : modèle local ou transfert vers 1min.ai (optionnel)

**Modèle local (recommandé pour la vie privée)** : un modèle de détection d'objets tourne sur la machine ; **aucune image n'en sort**, il n'y a donc ni transfert, ni sous-traitant, ni journal d'envois (voir [IA_LOCALE.md](IA_LOCALE.md)). Tout ce qui suit concerne le service tiers 1min.ai.

### Service tiers 1min.ai

À activer **caméra par caméra**, avec une case d'acceptation de l'avertissement ; réglage global réservé au super-administrateur.

- **Quand** : uniquement après une détection de mouvement locale, au plus une analyse par caméra toutes les *N* secondes (30 par défaut), plafond quotidien (200 par défaut).
- **Quoi** : **1 à 3 images** de l'événement, réduites à 1024 px de large et ré-encodées (métadonnées supprimées), **masques de confidentialité appliqués avant l'envoi** (les zones masquées sont noircies), plus une consigne fixe.
  Aucun nom, aucun identifiant d'utilisateur, aucune adresse de caméra, aucun mot de passe.
- **À qui** : 1min.ai (service tiers). Les images peuvent contenir des personnes identifiables (visage, silhouette, plaque d'un véhicule), donc des **données personnelles** : le transfert doit reposer sur
  votre information des personnes filmées et sur les conditions du fournisseur (lieu d'hébergement, durée de conservation, entraînement des modèles : **vérifiez-les, je n'ai pas pu les vérifier pour vous**).
  Si vous traitez des données de tiers (visiteurs, voisins, salariés), un **contrat de sous-traitance** (art. 28) est à prévoir.
- **Aucune reconnaissance faciale chez le tiers** : la consigne l'interdit explicitement et le format de réponse n'a pas de champ pour une identité.
- **Journal des envois** (`ai_log`, 30 jours) : quand, quelle caméra, combien d'images, quel volume, quel résultat. **Jamais le contenu.**
- **Désactivation** : couper le réglage global ou la caméra arrête immédiatement les envois ; l'enregistrement ne dépend jamais de l'IA.

## 4. Reconnaissance de visages locale (optionnelle)

Un visage utilisé pour **identifier** une personne est une **donnée biométrique** (art. 9) : traitement en principe interdit, hors exceptions. Voir [VISAGES.md](VISAGES.md) pour le détail ;
en résumé : désactivée par défaut, activation en deux temps avec accusé de lecture, masques appliqués **avant** analyse, analyse uniquement sur événement, personnes jamais nommées effacées
au bout de 7 jours, « tout effacer » disponible, aucune empreinte dans les réponses de l'application, rien n'est envoyé à un tiers. **À n'utiliser que dans le cadre domestique**,
pas pour contrôler un accès ni comme preuve.

## 5. Vos obligations pratiques

1. **Informer** : panneau visible pour les caméras visibles de l'extérieur ; informer proches, visiteurs, voisins concernés ; un salarié (aide à domicile, jardinier) doit être informé.
2. **Ne pas filmer** la voie publique, la propriété d'un voisin, les parties communes : utilisez les **masques de confidentialité**, en formes libres (Caméras → Zones et masques : posez des points pour suivre le contour d'un trottoir, d'une haie, d'une fenêtre voisine) ; vérifiez-les par un aperçu.
3. **Limiter la durée** : 7 jours par défaut ; ne verrouillez que ce qui sert (incident, preuve).
4. **Limiter les accès** : un compte par personne, droits par caméra ; retirez les accès à la fin d'un besoin (retrait du groupe `nvr_*` de l'annuaire : coupure en moins de 5 minutes).
5. **Droit d'accès et d'effacement** : une personne filmée peut demander à voir ou faire effacer ses images. Export (Relecture → Exporter) et effacement : verrouillage retiré puis purge,
   ou **Caméras → Stockage → Purger** ; pensez aux **copies hors site** déjà envoyées (supprimez-les sur le partage) et aux exports déjà remis.
6. **Registre et analyse d'impact** : en cadre strictement domestique, non requis ; au-delà (activité professionnelle, accueil du public), à examiner.

## 6. Conservation et effacement : ce que fait la machine

- **Purge automatique** des segments, images et clips au-delà de la rétention ; **réconciliation** disque/base ; **rien ne s'écrit ni ne se purge** si `/mnt/nvr` n'est pas monté.
- Les éléments **verrouillés** sont conservés jusqu'à déverrouillage (utilisez-le avec parcimonie).
- Le **journal d'audit** ne contient pas de contenu vidéo ; il est purgé chaque nuit au-delà de **365 jours** (réglage `audit_retention_days`, jamais moins de 30 jours).
- La **sauvegarde hors site** conserve ce que vous y avez envoyé selon la politique de VOTRE partage : elle n'est pas purgée par le NVR.
- Désinstallation : `./uninstall.sh` (conserve les données par défaut) ; `--delete-database`, `--delete-recordings`, `--delete-config` effacent, chacun avec une confirmation écrite.

## 7. Sécurité des données

Voir [SECURITY.md](../SECURITY.md) : accès contrôlés par caméra, chiffrement des secrets et des sauvegardes, HTTPS obligatoire, journal d'intégrité, durcissement des services.

## 8. Ce que je n'ai pas pu vérifier

- Les conditions réelles de 1min.ai (hébergement, conservation, usage des images) : documents du fournisseur à lire par vous avant d'activer l'IA.
- La licéité de votre cadrage précis (champ de vision de chaque caméra) : à contrôler sur place, caméra par caméra.

## Le son des caméras

- **Écouter en direct** n'enregistre rien : le son est coupé par défaut et ne se déclenche que par un clic sur le bouton haut-parleur.
- **Enregistrer le son** (case de chaque caméra, désactivée par défaut) est plus sensible que l'image : il peut capter des **conversations**. Ne l'activez pas pour un logement loué, un espace partagé, la voie publique ou le jardin d'un voisin.
  Là où il est utilisé, informez les personnes concernées. Détail dans [SON.md](SON.md).
- Les enregistrements avec son suivent la même rétention, les mêmes droits par caméra et la même purge que la vidéo.
