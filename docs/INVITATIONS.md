# Invitations par e-mail

Pour accueillir une personne qui **a déjà un compte dans l'annuaire LDAP** (Serveur LDAP Synology) : l'administrateur prépare ses caméras et lui envoie un lien. **L'annuaire n'est jamais modifié** : l'invitation ne crée aucun compte.

## Ce qui est vérifié
1. L'adresse saisie est cherchée dans l'annuaire (compte de service en **lecture seule**, filtre échappé) : elle doit correspondre à **exactement un** compte. Aucun compte, ou plusieurs comptes avec la même adresse : refus.
2. Ce compte doit appartenir à un groupe NVR (`nvr_admins`, `nvr_users` ou `nvr_viewers`), sinon il ne pourrait pas se connecter : refus avec la marche à suivre (l'ajouter au groupe, dans l'annuaire).
3. Il ne doit pas déjà avoir un compte NVR (ses droits se règlent dans *Utilisateurs*), ni une invitation déjà en attente.
4. Le SMTP doit être configuré (sinon aucun code de connexion ne partirait non plus) et le nom de domaine du panneau enregistré (pour fabriquer le lien). Si l'e-mail ne part pas, **rien n'est conservé**.
5. Seul le **super-administrateur** invite un compte administrateur.

## Ce que fait l'invitation (et ce qu'elle ne fait pas)
- L'e-mail contient un lien **à usage unique, valable 48 heures**. Le jeton est un secret de 256 bits : il n'est **jamais stocké** (seule son empreinte l'est) ni journalisé.
- **Le lien n'authentifie personne** et n'ouvre aucun accès : il affiche une page d'accueil puis envoie vers la **connexion habituelle** (mot de passe de l'annuaire, puis code de vérification par e-mail). Quelqu'un qui récupère le lien ne peut rien faire sans le mot de passe de la personne invitée.
- Les **droits par caméra préparés** (voir, PTZ, export) ne s'appliquent qu'à la **fin d'une connexion réussie du compte invité**, si son identifiant **et** l'adresse e-mail de l'annuaire sont identiques à ceux de l'invitation. Un autre compte qui se connecte après avoir ouvert le lien ne reçoit rien et l'invitation reste en attente. Un compte « lecteur » de l'annuaire n'a jamais PTZ ni export.
- Les **droits de rôle** (administrateur, utilisateur, lecteur) restent ceux des **groupes LDAP**.
- Après la connexion (et la lecture des codes de récupération au premier passage), une **page d'accueil guidée** présente les caméras de la personne, l'installation sur le téléphone (iOS : « Sur l'écran d'accueil » est indispensable pour les notifications) et le réglage des notifications.
- Un lien invalide (inconnu, expiré, révoqué, déjà utilisé) donne **toujours la même réponse** : on ne renseigne personne sur ce qui existe. Débit limité.

## Gestion
*Administration → Invitations* : envoyer, **renvoyer** (nouveau lien, l'ancien cesse de fonctionner ; 5 minutes minimum entre deux envois, 5 envois au plus), **révoquer**. Les invitations terminées depuis plus de 90 jours sont supprimées (adresses et noms ne sont pas gardés). Chaque action est dans le journal d'audit (sans jamais le jeton).

### Exiger une invitation pour les nouveaux comptes (super-administrateur, désactivé par défaut)
Par défaut, tout compte de l'annuaire qui appartient à un groupe NVR peut se connecter, comme avant : l'invitation est un confort. Si vous activez l'obligation, un compte de l'annuaire qui ne s'est **jamais connecté** est refusé (après vérification de son mot de passe, sans rien révéler à un tiers) tant qu'il n'est pas passé par le lien d'**une invitation qui lui est destinée**. Les comptes déjà créés ne changent pas.

## Ce qui a été éprouvé, et ce qu'il vous reste à tester
Éprouvé automatiquement : recherche par adresse contre un **vrai OpenLDAP** (adresse inconnue, hors groupe, ambiguë, injections de filtre refusées) ; envoi par un vrai serveur SMTP de test ; parcours complet dans un navigateur (lien, connexion, code reçu, codes de récupération, droits appliqués, accueil, usage unique, obligation d'invitation) ;
refus (autre compte, adresse modifiée, lien expiré / révoqué / falsifié), renvoi et limites, droits par rôle, absence de jeton en base et dans les journaux.
**À tester par vous** : l'envoi réel par votre SMTP, la correspondance exacte de l'attribut `mail` dans votre Serveur LDAP Synology (attribut configurable dans *Accès et annuaire*), le texte de l'e-mail dans vos messageries (courrier indésirable ?), et l'accueil sur vos téléphones (iOS et Android).
