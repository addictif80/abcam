# Refonte de l'interface (PC et PWA) — statistiques, vue d'ensemble 3D

> État : code et tests écrits et exécutés sur un navigateur de test (Chromium, WebGL logiciel). **Pas encore vu sur vos écrans réels** : voir « À regarder chez vous ».

## Direction

Sobre et professionnel : fond graphite, **une seule couleur d'accent** (bleu), police **Inter** embarquée, icônes SVG tracées dans un même style (plus aucun emoji), surfaces à bordure fine, verre dépoli pour les barres flottantes, mouvements discrets, respect de « réduire les animations ». Sombre uniquement (usage vidéo).

| Élément | PC | Téléphone / PWA |
|---|---|---|
| Navigation | rail latéral (principal, administration, compte, carte utilisateur) | barre du bas (Direct, Relecture, Événements, Stats) + feuille « Plus » |
| Bascule Maison / Absent | barre du haut, sur **toutes** les pages | idem (compacte) |
| Zones sûres (encoche, barre d'accueil) | — | `env(safe-area-inset-*)`, barre d'état translucide en application installée |

Tout vient de `app/public/css/app.css` (jetons, composants, coque). Les noms de classes historiques sont conservés : le direct, la relecture et le PTZ n'ont pas changé de logique (les 119 contrôles de bout en bout du direct passent).

## 3D (Three.js r188, MIT)

* **Aucun CDN, CSP inchangée** (`script-src 'self'`) : Three.js est compilé avec les scènes en modules ES minifiés (`app/public/js/scenes/`, ~560 Ko, ~140 Ko compressés), versionnés dans Git. Le serveur n'a besoin ni de Node ni de npm.
* Reconstruction : `cd ui && npm ci && npm run build`. Versions figées dans `ui/package.json`, intégrité (sha512) dans `ui/package-lock.json`, **empreintes SHA-256 des fichiers produits** dans `app/public/js/scenes/SHA256SUMS` (un test échoue si un fichier est modifié sans reconstruction).
* Trois scènes : **connexion / installation** (objectif en anneaux, ondes de détection sur un sol quadrillé, parallaxe au pointeur) ; **Statistiques** (carte de chaleur « ville » : une colonne par jour de la semaine × heure, glisser pour tourner, survol/toucher pour lire) ; **Vue d'ensemble** (plan 3D du site, caméras avec champ de vision, onde colorée à chaque détection, placement par glisser-déposer pour les administrateurs).
* Sobriété : pas d'ombres, ~170 instances, rendu à la demande, **pause onglet masqué ou hors écran**, résolution plafonnée (1,5× sur mobile), **immobile si « réduire les animations »**, repli propre sans WebGL (la liste/les graphiques 2D restent complets), perte de contexte gérée.
* Le plan de la vue d'ensemble est **stylisé** (maison, terrain, arbres génériques), pas un relevé de votre terrain : seules les positions et orientations de caméras sont à vous.

## Statistiques

* **Détections** (toute personne connectée, limitées à SES caméras) : totaux et évolution, personnes / véhicules / animaux / colis, temps cumulé, confiance moyenne, fausses alertes estimées par l'IA, histogramme empilé, répartition, carte de chaleur 3D, par caméra, par heure, records.
* **Utilisation** (administrateurs) : connexions et échecs par jour, utilisateurs actifs, appareils, minutes de **direct** et de **relecture** par personne et par caméra, actions (exports, instantanés, signets), accès refusés, codes de récupération utilisés.
* **IA** (super-administrateur) : analyses, échecs, non-envoyées, latence, crédits annoncés.
* **Les cumuls survivent à la rétention.** Les événements sont purgés à 7 jours, mais `stats_daily` (cumuls par jour, heure, caméra, type : aucune image ni vidéo) est **conservé 400 jours**. Il est recalculé toutes les 10 minutes (`nvr:stats-rollup`) **uniquement pour les jours entièrement couverts par la rétention** ; un jour plus ancien est figé. Le rattrapage initial (`--backfill`) ne s'exécute que si aucun cumul n'existe.
* Mesure du visionnage (`usage_daily`) : le direct envoie un battement par minute avec les caméras affichées (onglet visible, droit « voir » revérifié) ; la relecture compte une minute par minute de segments demandés. **La mesure commence à cette version** (rien d'avant). Pour la RGPD, c'est un traitement de données personnelles (qui regarde quoi) : à mentionner dans `docs/RGPD.md` et à limiter aux administrateurs, comme ici.

## Tests exécutés

Pest 380 (dont 14 de statistiques/vue d'ensemble/rollup/droits/empreintes), pytest inchangé, bout en bout : direct 119, authentification 55, IA 28 contrôles verts sur la nouvelle interface. Captures PC et mobile de toutes les pages : `tools/e2e/shots.js`.

## À regarder chez vous

1. **Sur un vrai téléphone** (Android et iPhone, navigateur puis application installée) : barre du bas, feuille « Plus », encoche, rotation, fluidité des scènes 3D (Statistiques, Vue d'ensemble) et de la connexion ; dites-moi si le rendu est saccadé pour que je réduise la qualité.
2. **Placer vos caméras** sur la vue d'ensemble (« Placer les caméras ») et vérifier que les ondes apparaissent lors d'une vraie détection.
3. **Le direct et le PTZ** dans la nouvelle coque (plein écran, joystick, patrouilles) : la logique est inchangée mais le style a été refait.
4. Les pages d'administration longues (Caméras, Accès) : revues par captures, pas encore retouchées une à une.

## Limites connues

* Pas de thème clair.
* La mesure de visionnage du direct dépend du navigateur ouvert (un flux regardé hors du panneau, par exemple un lecteur externe, n'est pas compté).
* Le plan 3D est générique ; pas d'import de plan.
