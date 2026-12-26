# Phase 3 : comptes et sécurité d'accès

## Ce qui est livré

### Qui peut se connecter
- **Compte local de secours = « super-administrateur »** : mot de passe Argon2id + code TOTP, **toujours** (jamais dispensé, même sur un appareil de confiance). Créé en ligne de commande. Il reste utilisable quand l'annuaire ou le SMTP sont en panne.
- **Comptes de l'annuaire LDAP** (Serveur LDAP Synology ou tout OpenLDAP) : le mot de passe est vérifié par un **bind à leur nom** ; un compte local de même identifiant l'emporte toujours (un annuaire ne peut pas usurper le compte de secours). La fiche locale (identifiant, nom, e-mail, rôle) est créée à la première connexion et **suit l'annuaire** à chaque connexion et à chaque relecture.
- **Groupes → rôles** : `nvr_admins` → administrateur, `nvr_users` → utilisateur, `nvr_viewers` → lecteur (noms modifiables) ; si la personne est dans plusieurs groupes, le plus privilégié l'emporte ; dans aucun → refusée. Schéma Synology : `posixGroup` + `memberUid` (et `groupOfNames` / `member`).
- **Droits par caméra** (écran *Utilisateurs*) : voir / piloter / exporter, par personne. Un lecteur n'a jamais PTZ ni export. Un administrateur voit tout. Réglage « nouveaux comptes : aucune caméra / voir toutes les caméras ».

### Réglage par le super-administrateur (écran *Accès*)
- **LDAP** : serveur, port, LDAPS ou StartTLS (le LDAP en clair est refusé), DN de base, compte de service en **lecture seule**, groupes, filtre, attributs. Boutons **Tester la connexion** (TLS, compte de service, base, présence des 3 groupes) et **Essayer la connexion d'une personne** (rôle, groupes et e-mail résultants, sans ouvrir de session ; le mot de passe n'est pas conservé).
- **Certificat** : vérifié par défaut (chaîne **et nom du serveur**). Case **« Vérifier le certificat »** à décocher pour un certificat auto-signé (cas par défaut du Serveur LDAP Synology) : accepté **uniquement** si le serveur est joint par une adresse privée, Tailscale ou loopback (10.x, 172.16-31.x, 192.168.x, 100.64-127.x, fd7a:…, ::1). Une IP publique, ou un nom qui se résout (même en partie) vers une adresse publique, est refusée. La liaison reste chiffrée.
- **SMTP** : serveur, port, STARTTLS / TLS implicite / aucun (aucun = réseau privé seulement), identifiant, mot de passe, expéditeur, même case de vérification de certificat (même garde-fou). Bouton **Envoyer un test** (avec les valeurs saisies, même non enregistrées).
- Les mots de passe (compte de service, SMTP) sont **chiffrés AES-256-GCM**, jamais renvoyés à l'écran, jamais dans le journal d'audit ni dans les messages d'erreur ; champ vide = conserver.
- **Ré-authentification exigée** : l'écran *Accès* n'est ouvert qu'après une **vraie connexion** (mot de passe + code) de moins de 30 minutes ; une session rétablie par « rester connecté » ne suffit pas (un cookie volé ne permet pas de changer l'annuaire).
- **Seul le super-administrateur** règle LDAP / SMTP. Un administrateur issu de l'annuaire gère les caméras et les droits des utilisateurs non administrateurs, mais ne peut pas modifier l'annuaire qui l'authentifie, ni toucher aux comptes locaux ou aux administrateurs.

### Double authentification et appareils
- **Code par e-mail** (comptes de l'annuaire) : 6 chiffres, valable **10 minutes**, **usage unique** (atomique), empreinte HMAC en base (jamais le code), **5 essais** par code, **3 envois** par défi avec **30 s** entre deux. Si l'e-mail ou le SMTP manque, la connexion est **refusée avec une explication** (échec fermé) ; l'administrateur peut désactiver cette exigence (*Politique de connexion*).
- **10 codes de récupération** par personne (10 caractères, HMAC, usage unique), affichés **une seule fois** à la première connexion (page *Mon compte*), régénérables. Jamais recréés à l'insu de la personne.
- **Appareil de confiance 30 jours** (case sur l'écran du code) : pas de code par e-mail sur cet appareil. Jamais pour le compte TOTP.
- **Connexion persistante** (case « Rester connecté ») : cookie `sélecteur.validateur` (validateur 256 bits, **haché**, **renouvelé à chaque usage**), 90 jours d'**inactivité** au plus, cookie chiffré / `Secure` / `HttpOnly` / `SameSite=Lax`. Un validateur faux sur un sélecteur connu (jeton rejoué ou volé) **révoque l'appareil** et est journalisé. La déconnexion coupe la persistance de l'appareil.
- **Appareils listés et révocables** (*Mon compte* : libellé « Chrome sur Android », dernier usage, IP) ; l'administrateur peut retirer les appareils d'un compte ou le désactiver.

### Retrait d'accès
- Les groupes d'un compte de l'annuaire sont **relus au plus toutes les 2 minutes** (réglable : `NVR_LDAP_RECHECK`, 5 à 300 s) à chaque requête de page, d'API **et de flux** (contrôle `auth_request` de go2rtc) : retiré de ses groupes ⇒ session refusée à la requête suivante (< 5 minutes garanties), appareils révoqués ; changement de groupe ⇒ nouveau rôle (donc nouveaux droits PTZ / export) sans reconnexion.
- Annuaire injoignable pendant une session : le dernier état connu est conservé **15 minutes au plus** (jamais d'élargissement de droits), puis la session est refusée. LDAP désactivé dans l'écran *Accès* ⇒ plus aucun compte de l'annuaire ne passe.

### Architecture (écart par rapport au plan, à signaler)
Le LDAP n'est **pas** interrogé par l'extension PHP mais par **`nvr-core`** (module Python `ldap3`, lecture seule) : l'essai a montré qu'avec libldap le réglage TLS est **global au processus et figé après la première connexion** (un même processus PHP-FPM ne peut pas passer de « vérifier » à « ignorer » le certificat : échecs intermittents selon le processus qui répond). Dans `nvr-core`, chaque connexion a son propre contexte TLS. Le panel envoie la configuration et l'identifiant sur le **socket Unix local** ; le mot de passe d'une personne n'y fait que transiter (jamais journalisé ni conservé). Aucun paquet `php-ldap` n'est nécessaire.

## Configurer le Serveur LDAP Synology (indications)
1. *Paquet « Serveur LDAP »* : activer ; noter le **DN de base** (ex. `dc=exemple,dc=local`). Port **636** (LDAPS) ; certificat auto-signé par défaut → décocher « Vérifier le certificat » (adresse Tailscale).
2. Créer les **groupes** `nvr_admins`, `nvr_users`, `nvr_viewers` et y placer les personnes.
3. Créer un **compte de service en lecture seule** (ex. `nvr-lecture`) : son DN est `uid=nvr-lecture,cn=users,<DN de base>`. Il n'a besoin d'aucun droit d'écriture.
4. Dans *Accès* : serveur = IP Tailscale du Synology, port 636, LDAPS, DN de base, DN et mot de passe du compte de service → **Tester la connexion** (les trois groupes doivent être « trouvés ») → **Essayer la connexion d'une personne** → **Enregistrer** (case « Autoriser la connexion… » cochée).
5. *Utilisateurs* : après la première connexion d'une personne, cochez les caméras qu'elle peut voir / piloter / exporter.

## Vérifié
- **Vrai OpenLDAP** (`tools/ldap/slapd.sh`, schéma façon Synology, LDAPS et StartTLS, certificat auto-signé) et **vrai serveur SMTP** (`tools/smtp/fake_smtp.py`, STARTTLS et TLS implicite, authentifié) :
  - pytest (37 tests LDAP) : bind, rôles, refus (mauvais mot de passe, vide, NUL, inconnu, sans groupe, 1001 caractères), **injections** de filtre / DN dans l'identifiant, filtre ambigu, StartTLS, **vérification réelle** (certificat approuvé + bon nom accepté ; nom absent du certificat refusé ; auto-signé refusé), alternance vérifié / ignoré dans un même processus, compte de service refusé ou sans mot de passe, serveur injoignable, validation de configuration.
  - Pest : e-mail (STARTTLS, TLS implicite, mauvais mot de passe sans fuite, injection d'en-tête, serveur injoignable) ; **tout le parcours de connexion** (code à usage unique, 5 essais, expiration, renvois, codes de récupération, appareil de confiance, connexion persistante et rotation, jeton rejoué, 90 jours, déconnexion, compte désactivé, retrait d'accès, changement de rôle, annuaire en panne, LDAP désactivé, contrôle des flux) ; droits (super-administrateur, administrateur de l'annuaire, matrice par caméra) ; validation stricte des réglages ; aucun secret dans les réponses ni le journal.
  - **Essai navigateur de bout en bout (55 vérifications)** avec ce vrai annuaire et ce vrai SMTP : réglage LDAP/SMTP saisi dans l'écran *Accès*, certificat refusé puis ignoré, IP publique refusée, groupe mal nommé signalé, connexion de plusieurs comptes, e-mail du code lu sur le serveur SMTP, codes de récupération, appareil de confiance, persistance et jeton rejoué, droits par caméra (200 / 403), retrait d'un groupe → session coupée en quelques secondes, rôle suivant l'annuaire.
- **Corrigé en route** : intermittence « Can't contact LDAP server » due au TLS global de libldap (voir *Architecture*).

## À tester par vous (non vérifié)
- Votre **Serveur LDAP Synology** réel : schéma exact des groupes (`memberUid` attendu), attribut e-mail (`mail`), nom (`cn`) ; si votre filtre utilisateur diffère (`uid` ou `sAMAccountName`), ajustez dans *Réglages avancés*.
- Réception réelle des **e-mails de code** (votre SMTP, dossier indésirables) et délai de remise.
- **Retrait d'accès sur un flux déjà ouvert** (limite connue ci-dessous).
- Connexion persistante et appareil de confiance sur **vrais téléphones** (Android, iOS : cookies en navigation privée, mode « web app » iOS).

## Limites connues
- Un **flux vidéo déjà ouvert** (WebRTC direct sur le port 8555, ou MSE en cours) n'est pas coupé au retrait d'accès : seules les nouvelles connexions sont refusées (la session de la page l'est < 5 min). Fermer l'onglet ou recharger suffit à perdre l'accès.
- La désactivation du certificat vérifie le **type d'adresse** du serveur au moment de l'enregistrement ; un nom DNS qui changerait ensuite de cible n'est pas re-contrôlé.
- Une personne retirée puis ré-ajoutée dans un groupe retrouve son compte et ses droits par caméra (ils sont conservés) ; retirez-les dans *Utilisateurs* si besoin.
- Épinglage du certificat du serveur (empreinte) et envoi de l'e-mail par file d'attente ne sont pas encore proposés (la file arrive avec les notifications, phase 4).
