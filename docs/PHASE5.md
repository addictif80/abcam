# Phase 5 — Analyse par IA (1min.ai, ou modèle local)

> **Mise à jour : l'IA peut aussi tourner localement** (YOLOX, aucune image envoyée) : voir [IA_LOCALE.md](IA_LOCALE.md). Le reste de ce document décrit le fournisseur tiers 1min.ai.

> État : code et tests écrits ; **jamais exécuté contre le vrai 1min.ai** (`api.1min.ai` est inaccessible depuis l'environnement de développement). Tout ce qui touche au vrai service est dans « À tester chez vous ».

## Principe : l'IA est un bonus, jamais une dépendance

```
flux secondaire → détection de mouvement locale (phase 2) → ÉVÉNEMENT créé, enregistré, notifié
                                                              └─► (si activée pour cette caméra) file d'analyse
                                                                    └─► 1 à 3 images, masques appliqués → 1min.ai
                                                                          └─► réponse validée → l'événement est enrichi
```

* `EventManager.start()` crée l'événement **avant** toute IA et ne l'attend jamais (test : fournisseur « suspendu » 20 s, événement créé en < 1 s).
* L'enregistrement, le tampon de pré-roll, le clip et l'image ne passent **jamais** par le module IA.
* La notification attend l'IA **au plus 12 s** (`Notifier::AI_WAIT`) ; passé ce délai, ou si l'IA échoue, l'alerte part comme « Mouvement ».
* Panne, lenteur, clé refusée, crédits épuisés, débit limité, réponse illisible : l'événement reste tel quel, le statut `ai_status` dit pourquoi, l'écran *IA* l'affiche.

## Ce qui part chez le tiers (RGPD)

* **Désactivée par défaut**, double verrou : réglage global (super-administrateur) **et** activation caméra par caméra avec case de reconnaissance (« des images seront envoyées à un service tiers… ») ; qui et quand sont conservés.
* Déclenchement **uniquement sur mouvement**, 1 à 3 images par événement (1 par défaut : 2), au plus une analyse par caméra toutes les *N* s (30 par défaut), quota quotidien global (200 par défaut, 0 = illimité).
* **Masques de confidentialité appliqués avant l'envoi** (pixels noircis) ; s'il existe des zones surveillées, tout ce qui est hors zone est noirci aussi ; le masque l'emporte sur la zone. Image réduite à 1024 px de large, ré-encodée, **métadonnées supprimées**, en mémoire (aucune copie sur disque). Si le masquage échoue, **l'image ne part pas**.
* **Aucune reconnaissance faciale** : l'instruction l'interdit explicitement, la réponse n'a pas de champ pour cela, la description ne doit identifier personne.
* **Journal des envois** (`ai_log`, 30 jours) : quand, quelle caméra, quel événement, combien d'images, quel volume, quel résultat. Jamais le contenu.

## Réponse du modèle = donnée, jamais instruction

* Le prompt demande **uniquement** un objet JSON de six clés : `person`, `vehicle`, `animal`, `package` (booléens), `confidence` (0–100), `description` (≤ 140 caractères).
* Validation **stricte** (`parse_analysis`) : exactement ces six clés, types exacts (un `"true"` ou `1` est refusé), bornes, pas de `NaN`, pas de texte autour (seul un bloc ```` ```json ```` est toléré). Sinon : `bad_response`, **rien** de la réponse n'est repris.
* La description est nettoyée (caractères de contrôle et de bidirectionnalité retirés, `<` `>` neutralisés, 140 caractères) et affichée via `textContent` / échappement Blade. Le texte lu *dans* l'image (panneau, affiche, plaque) ne peut rien commander : seule la structure validée est exploitée, et aucun champ ne déclenche une action (ouvrir, appeler, exécuter).
* Les erreurs du fournisseur sont réduites à un code court (`auth`, `credits`, `rate`, `request`, `timeout`, `server`, `network`, `bad_response`, `config`). **Leur corps n'est jamais répercuté** (point faible de familyboard).

## Client 1min.ai (d'après la documentation actuelle)

* `POST https://api.1min.ai/api/assets` (multipart, champ `asset`) → clé d'image ; puis `POST /api/chat-with-ai` avec `{"type":"UNIFY_CHAT_WITH_AI","model":…,"promptObject":{"prompt":…,"attachments":{"images":[clés]}}}` ; en-tête **`API-KEY`** (familyboard : Bearer et texte seul — corrigé). Réponse : `aiRecord.aiRecordDetail.resultObject[0]`.
* Statut `PROCESSING` (> ~90 s) : on interroge `GET /api/results/{uuid}` **sans renvoyer** la requête (déjà facturée), 45 s au plus.
* Délais stricts (connexion 5 s, lecture 40 s). L'adresse est **fixe** ; seule la variable d'essai `NVR_AI_BASE_URL` (jamais définie en production) la change, et rien de reçu par le service ne peut la modifier.
* La clé est chiffrée en base (AES-256-GCM, `settings`), jamais renvoyée à l'écran ni écrite au journal d'audit, transmise à `nvr-core` par le socket Unix et gardée en mémoire seulement.
* **Fournisseur interchangeable** : `AiManager` ne connaît qu'une fabrique de fournisseur ayant `analyze(images) → ProviderResult` ; un modèle local s'ajoutera en écrivant une seconde classe.
* Modèle configurable (texte libre `[A-Za-z0-9._:/-]`, ≤ 60 caractères). Il doit comprendre les images. Le test de connexion **ne détecte pas** un modèle sans vision.

## Protections

| Situation | Comportement |
|---|---|
| Quota du jour atteint | événement `skipped:quota`, compté, aucun envoi ; repart le lendemain (heure du serveur) |
| Moins de *N* s depuis la dernière analyse de la caméra | `skipped:interval` |
| File pleine (10) | `skipped:queue` |
| Clé refusée (401) | **suspendue jusqu'au changement de clé** |
| Crédits épuisés (402 / code *credit*) | suspendue 30 min, puis nouvel essai |
| 429 | suspendue selon `Retry-After` (30 s au moins) |
| 400/404/413/422 (modèle inconnu…) | suspendue 1 h ou jusqu'au changement de modèle/clé |
| Pannes serveur/réseau/délai/réponse illisible | disjoncteur après 3 échecs de suite : 1 min, doublant jusqu'à 15 min ; un succès le réarme |
| Aucune image exploitable de la caméra | rien ne part, statut `failed` |

## Écran « IA » (super-administrateur, connexion récente)

Avertissement RGPD, clé (jamais réaffichée), modèle, quota, **Tester la connexion** (requête texte minimale, aucune image), réglages par caméra (activation avec reconnaissance, 1–3 images, délai minimal, option « ne pas notifier quand l'IA ne reconnaît rien »), consommation du jour et des 7 derniers jours, crédits annoncés par 1min.ai, dernière erreur, journal des envois.
Événements : la page affiche étiquettes reconnues, description et modèle ; les notifications portent le type reconnu (une personne **et** un véhicule : les préférences s'appliquent à chacun) et la description.

## Tests exécutés (simulés)

* pytest : 70 tests (`core/tests/test_ai.py`) — schéma strict (30 cas rejetés), masques et suppression des métadonnées sur de vraies images (ffmpeg), client contre `tools/ai/fake_1min.py` (en-têtes, multipart, PROCESSING sans renvoi, 401/402/429/503, délai, réseau), quota, délai minimal, disjoncteur, clé refusée, chaîne complète avec thread, indépendance de l'événement. Suite complète : 235 passés, 38 ignorés (LDAP, MariaDB, go2rtc réel selon les variables).
* Pest : 12 tests (`AiAdminTest`) — droits, clé chiffrée et jamais renvoyée, validation, synchronisation, reconnaissance par caméra, audit sans secret, notifications (attente de l'IA, repli « Mouvement », préférences multiples, suppression optionnelle).

## À tester chez vous (non vérifié ici)

1. **Vrai 1min.ai** : clé → *Tester la connexion* ; puis activer une caméra, passer devant : l'événement doit devenir « Personne » avec une description en quelques secondes. Vérifiez que le **modèle choisi accepte les images** et que le format de réponse JSON est respecté (sinon `bad_response` : changez de modèle).
2. Les **crédits consommés** par analyse chez 1min.ai (l'écran affiche ceux qu'il annonce) pour régler quota et nombre d'images.
3. Que les **masques** noircissent bien ce qui doit l'être : consultez une image d'événement et comparez avec vos zones (les images envoyées ne sont pas conservées).
4. La **fausse alerte « arbre dans le vent »** : activez *Ne pas notifier quand l'IA ne reconnaît rien* sur une caméra et observez.
5. Coupure réseau / clé erronée : l'événement doit rester notifié comme « Mouvement ».

## Limites connues

* Une analyse en cours n'est pas annulée si l'on désactive la caméra ; elle se termine puis plus rien ne part.
* L'attente de l'IA par les notifications est fixe (12 s) ; au-delà l'alerte part en « Mouvement » et la réponse tardive enrichit seulement l'événement.
* Courte fenêtre (≈ 1 s) entre la création de l'événement et sa marque « en attente » pendant laquelle une notification pourrait partir sans attendre l'IA.
* Pas de modèle local fourni (interface prête).

## Alerte « après analyse » et réglage du seuil (ajout)

**Alerte après analyse** (par caméra, écran IA) : la notification attend le verdict de l'IA (5 à 60 s, 20 par défaut) et n'est PAS envoyée si l'IA a vu le mouvement et n'y a rien reconnu (feuilles, ombres, insectes, phares). En mode « immédiat » (défaut), l'alerte part tout de suite et l'IA la précise ensuite.
* **Fail-open** : panne, délai dépassé, quota, clé refusée, coupure, IA désactivée → l'alerte part quand même. Une défaillance de l'IA ne fait jamais perdre une alerte.
* Une rafale (délai minimal entre deux analyses) hérite du verdict de l'analyse précédente de la caméra : un arbre dans le vent ne réveille plus personne dix fois de suite.
* L'attente d'une caméra ne retarde plus les autres (le notificateur reporte l'événement sans bloquer les suivants).
* Chaque alerte retenue est tracée (`notification_log`, « skipped:ai-none ») et comptée dans l'écran IA.

**Réglage du seuil** (par caméra : désactivé / « je propose, vous décidez » / automatique) :
* L'IA sait qu'une alerte est **fausse**, jamais qu'une détection a été **manquée**. On ne corrige donc que dans le sens « moins sensible », et on revient vers votre réglage quand les fausses alertes disparaissent.
* Baisse d'un cran si ≥ 70 % de fausses alertes sur ≥ 25 événements jugés ; remontée si ≤ 15 % sur ≥ 40. Un changement par 24 h, jamais plus sensible que votre réglage (la « base »), jamais plus de 3 crans en dessous, jamais sous 2.
* **Garde-fou** : 3 jours après une baisse, si les détections confirmées par l'IA ont chuté de plus de 60 %, la baisse est annulée et le réglage automatique suspendu 7 jours.
* Un réglage manuel de la sensibilité devient la nouvelle base.
* **Zone suspecte** : quand les fausses alertes se concentrent au même endroit (arbre, drapeau), l'écran propose « Ignorer cette zone » (ajoute un masque, jamais automatique).
* Historique de chaque changement dans l'écran IA et dans le journal d'audit.
