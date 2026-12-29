# Users

## Scopes et routes natives (26/11/2026)

Back, BO et App. Le BO conserve `/users` ; App fournit `/register`, `/activate`, `/profile` et `/verify-email-change`.

Les anciennes pages de sondage `Page users` dans App et Front ont été retirées. Tooling retire automatiquement leurs relais et sources générés à la prochaine synchronisation, si leurs empreintes sont intactes. Les endpoints PHP de ping et les contrôles métier restent inchangés.

## Cohérence ORM et migrations Doctrine (novembre 2026)

Les métadonnées ORM déclarent explicitement `uniq_symsvel_users_email` sur `email` et `enabled DEFAULT true`, conformément à la migration Schema initiale immuable. Cette cohérence évite que `make:migration` propose de supprimer les contraintes ou valeurs par défaut des modules natifs dans les projets utilisateurs. Ne pas réécrire la migration initiale déjà publiée. Validation attendue : CI, puis `make:migration` sur une installation XT avec les modules migrés, en vérifiant l'absence de SQL parasite sur leurs tables.

### Visibilité des tests ignorés

La CI affiche les raisons des tests PHPUnit ignorés avec `--display-skipped` (directement ou via le script Composer QA). Un test ignoré ne devient pas bloquant pour autant : les motifs sont examinés pour distinguer prérequis absents et couverture manquante.

## Authentification App (14/11/2026)

`Auth/UserIdentityProvider` implémente les contrats `PasswordPrincipal` et `PrincipalStatus` du module Auth. Il n'accepte que le contexte `app`, consulte l'entité ORM `User`, vérifie le mot de passe Argon2id et l'état `enabled`, et renvoie un `TokenSubject('app', id)` uniquement pour un utilisateur persistant et actif. La vérification de statut rejette systématiquement le contexte BO. Le fournisseur est enregistré comme service, **sans alias global** : la composition Auth BO/App reste à réaliser dans un composant adapté, sans rendre Users obligatoire en BO seul.

Composer référence `symsvel-framework/module-auth:dev-dev` via le catalogue Satis privé, pour la phase de développement. Les tests unitaires couvrent les contrats et les rejets avant accès BDD. Un test d'intégration ORM SQLite en mémoire couvre connexion réelle, mauvais mot de passe, isolation BO/App et suppression du compte. La configuration ORM de ce test active les lazy objects natifs PHP 8.4. **Aucun endpoint ni firewall n'est ouvert ; la CI de cette passe reste à confirmer.** Les crash-tests multi-SGBD et la désactivation des comptes restent à couvrir.

## Composition des identités par contexte (14/11/2026)

`UserIdentityProvider` déclare désormais `ContextOwnedIdentity::authContext()` = `app` et est enregistré sous le tag `symsvel.auth.identity_provider`. Sa présence est facultative pour Auth et n'est pas requise dans les installations BO seules. CI de cette passe à confirmer.

## Récupération de mot de passe App (15/11/2026)

`UserPasswordResetIdentity` implémente `PasswordResetIdentity` du module Auth pour le seul contexte `app`. Il retrouve un utilisateur actif par email et remplace son empreinte de mot de passe uniquement si elle est Argon2id. L'accès DBAL utilise la connexion partagée pour permettre une transaction globale entre consommation du jeton, changement du mot de passe et révocation des sessions. Le service est enregistré sous `symsvel.auth.password_reset_identity`, sans dépendance d'Auth envers Users. Les endpoints, l'orchestration transactionnelle et les tests d'intégration complets restent à réaliser. CI de cette passe à confirmer.

## Adresse de récupération et contrat Auth (15/11/2026)

Le fournisseur `UserPasswordResetIdentity` implémente désormais `PasswordResetIdentity::recoveryEmail(TokenSubject): ?string`. **Il renvoie intentionnellement `null` tant qu'aucun état persistant de vérification de boîte e-mail n'existe pour les comptes App.** La présence de `email` et `enabled` ne prouve pas la propriété de la boîte. Aucun message de récupération n'est donc envoyé via cet adaptateur ; `PasswordResetDispatch` abandonne après contrôle anti-abus. Les contrats de recherche et de remplacement transactionnel de mot de passe restent inchangés.

Ce comportement temporaire est volontairement fermé et testé dans `UserPasswordResetIdentityRecoveryEmailTest`. Une évolution future devra définir et vérifier le processus de confirmation d'adresse auprès du propriétaire du compte, avec migration et tests correspondants, avant d'autoriser la délivrance des liens. Aucune route HTTP n'est ajoutée. CI et crash-tests locaux à confirmer.

### Correctif CI : provenance du contrat Auth (15/11/2026)

Le nouveau test du contrat `PasswordResetIdentity::recoveryEmail()` a échoué pendant le chargement de `UserPasswordResetIdentity` : l'interface `SymSvel\\Module\\Auth\\Identity\\PasswordResetIdentity` était absente de la dépendance Composer installée. L'interface est présente sur la branche `dev` du dépôt Auth, mais pas sur `main` au moment de l'audit. La version exacte résolue par Satis dans les jobs rouges reste à confirmer.

Pour le canal de développement, `composer.json` donne maintenant priorité au dépôt VCS Auth avant le catalogue Satis, tout en conservant `dev-dev`. La CI affiche `composer show symsvel-framework/module-auth` et vérifie explicitement l'existence de l'interface après `composer install`, avant `composer qa`. Aucun contrat métier, schéma ou service de production n'est modifié. Cette priorité VCS est limitée au travail sur `dev` : à la stabilisation, revenir à une release Auth publiée et indexée dans Satis. **CI à confirmer.**

### Correctif Composer : stabilité des dépendances transitives Auth (15/11/2026)

Après résolution d'Auth depuis sa branche `dev`, Composer a rejeté `symsvel-framework/module-mails:dev-dev` en dépendance transitive : la stabilité `dev` n'est pas autorisée implicitement par les dépendances indirectes lorsque le projet racine conserve son `minimum-stability` par défaut. Auth dépend de Mails et Settings, et Mails dépend lui-même de Settings.

Le `composer.json` du module déclare désormais explicitement, à la racine, `module-auth`, `module-mails` et `module-settings` en `dev-dev` et pointe en priorité sur leurs dépôts Git `dev`, avant le catalogue Satis. Cela autorise uniquement ces dépendances de développement, sans abaisser globalement `minimum-stability`. Le workflow CI affiche les trois versions installées et vérifie toujours la présence de `PasswordResetIdentity`.

**Portée temporaire du canal dev :** ces contraintes explicites sont à remplacer par des versions publiées cohérentes lorsque les trois modules seront stabilisés. Pas de modification du runtime ou du contrat métier. CI de cette correction à confirmer.

## Vérification persistante des e-mails (15/11/2026)

**Décision validée :** l'adresse doit avoir été confirmée avant qu'un lien de récupération du mot de passe puisse y être envoyé, y compris pour le premier administrateur créé pendant le Setup. Le propriétaire de la donnée reste le module Users ; Auth reste responsable des jetons, Mails de l'envoi.

La migration additive `Migration/Version20261115000002.php` ajoute `email_verified_at` (`datetime_immutable`, nullable) à la table du module. La migration initiale publiée n'est pas réécrite. L'entité `User` expose `getEmailVerifiedAt()` et initialise implicitement la nouvelle propriété à `null`. Les comptes existants, ainsi que les nouveaux comptes créés par le Setup ou les constructeurs, restent donc **non vérifiés** tant qu'aucun parcours de confirmation sécurisé n'a persisté une date. Aucun compte n'est vérifié automatiquement à la migration.

`UserPasswordResetIdentity::recoveryEmail()` consulte la connexion DBAL partagée et retourne l'adresse uniquement si le contexte vaut `app`, le compte est actif (`enabled`) **et** `email_verified_at IS NOT NULL`. Sinon, il retourne `null` sans envoi. La recherche du sujet et le remplacement transactionnel du mot de passe ne changent pas.

Tests : `EmailVerificationMigrationTest` vérifie les mutations `Schema` et leur annulation sans toucher aux colonnes préexistantes ; `UserPasswordResetIdentityVerifiedMailboxTest` couvre le refus sans vérification, l'isolation du contexte, le passage à un état vérifié simulé en base puis le refus du compte désactivé.

**Limites du chantier :** la confirmation d'adresse par jeton à usage unique, la persistance sécurisée de la confirmation et la gestion d'un changement d'adresse ne sont **pas encore développées**. Aucun endpoint de demande de récupération n'est ouvert. La CI des nouveaux commits et les crash-tests locaux de la compilation/exécution multi-SGBD restent à confirmer. Ne jamais renseigner `email_verified_at` à partir d'une simple saisie d'adresse ou d'une authentification locale.

## Confirmation de boîte mail App : propriétaire du compte (15/11/2026)

`UserPasswordResetIdentity` implémente également `EmailVerificationIdentity` et est enregistré sous `symsvel.auth.email_verification_identity`. `confirmEmail(subject, emailHash, now)` vérifie le contexte `app`, l'empreinte SHA-256 de l'adresse **actuellement enregistrée**, l'activation du compte et l'absence de confirmation antérieure. La mise à jour DBAL est conditionnelle pour empêcher qu'un changement d'adresse soit validé par un ancien jeton.

Auth consomme le jeton dans la même transaction que cette mise à jour. Aucun compte User n'est confirmé par défaut et le module n'est pas exigé pour une installation BO seule. `UserEmailVerificationTest` vérifie contexte, empreinte, succès unique, désactivation et changement d'adresse.

L'envoi de mail, les endpoints et les crash-tests multi-SGBD restent à développer ; CI à confirmer.

## Correctif CI des tests de confirmation (15/11/2026)

Le test `UserPasswordResetIdentityRecoveryEmailTest` crée désormais sa table `symsvel_users` dans SQLite en mémoire avant la lecture DBAL du fournisseur. Le test de migration utilise `Table::getPrimaryKey()` au lieu de la méthode inexistante `hasPrimaryKey()`. `composer.json` déclare explicitement `doctrine/migrations:^3.9`, indispensable pour charger les migrations du module (`AbstractMigration`) lors des tests. Cette dépendance ne change pas le modèle d'authentification.

Les tests restent isolés de toute base de projet et ne présupposent plus une table absente. Aucune migration publiée ni logique métier de vérification n'a été modifiée dans cette passe. CI et crash-tests locaux à confirmer.

## Adresse App éligible à la demande de confirmation (15/11/2026)

`UserPasswordResetIdentity` expose désormais `EmailVerificationIdentity::pendingVerificationEmail()` pour un utilisateur `app` actif, avec `email_verified_at IS NULL`. Le service interne Auth dispose ainsi de l'adresse réellement enregistrée, sans jamais faire confiance à une adresse fournie par le navigateur. Les comptes déjà vérifiés et les contextes BO sont rejetés. Tests de l'éligibilité avant/après confirmation et de l'isolation des contextes ajoutés.

Users reste facultatif en installation BO seule, sans route App supplémentaire. CI et crash-tests de cette passe à confirmer.

## Diagnostic des accès GitHub privés dans les CI (15/11/2026)

Le workflow `qa.yml` fournit explicitement le secret GitHub Actions `SYMSVEL_READ_TOKEN` à Composer via `COMPOSER_AUTH` (`github-oauth`). Avant installation, il refuse un secret absent et contrôle en lecture, par l'API GitHub, l'accès aux dépôts privés `symsvel-module-auth`, `symsvel-module-mails` et `symsvel-module-settings`. En cas d'absence, d'expiration ou de permissions insuffisantes, la CI échoue avec un diagnostic explicite **avant** `composer install` plutôt qu'un message générique de Composer. La valeur du jeton n'est jamais affichée. Les runners auto-hébergés ne doivent pas dépendre d'une authentification Composer laissée dans leur cache local.

**Configuration à maintenir :** secret `SYMSVEL_READ_TOKEN` lisible dans chacun des trois dépôts GitHub Actions (ou via une configuration de secrets autorisée), avec droits de lecture sur les dépôts privés requis. Un `GITHUB_TOKEN` standard limité au dépôt du workflow ne suffit pas pour ces dépendances inter-dépôts. Un jeton révoqué ou expiré doit être remplacé dans les secrets GitHub, pas en dur dans `composer.json` ou les logs. CI de ce correctif à confirmer ; aucune modification du runtime.

## Décision de vérification e-mail App (16/11/2026)

La confirmation de l'adresse reste **obligatoire** pour les comptes Users/App. Un changement d'adresse rend la nouvelle adresse non vérifiée jusqu'à confirmation. La dispense consentie au développeur lors du Setup local ne concerne que l'unique administrateur initial `ROLE_DEV` du BO et **ne s'applique jamais aux Users**. Les protections de récupération de mot de passe fondées sur `email_verified_at` demeurent actives. Cette règle est validée ; la validation opérationnelle des parcours App demeure distincte des CI unitaires.

## Inscription et activation obligatoirement vérifiée (16/11/2026)

`POST /apiopen/users/register` (Users) reçoit une adresse, un mot de passe et une langue FR/EN, sans session. `UserRegistration` gère la création en DBAL sur `symsvel_users` avec e-mail normalisé, mot de passe Argon2id (12 à 1024 octets), `email_verified_at = NULL` et `enabled = true`. Il consomme avant écriture le quota de `PasswordResetLimiter::allowRegistration` fourni par Auth ; les doublons et requêtes limitées ne modifient jamais les comptes existants. L'API retourne uniformément `202 {status:accepted}` pour toute entrée valide, sans révéler l'existence du compte.

Si un compte vient d'être créé, `UserRegistrationController` déclenche `EmailVerificationDispatch` d'Auth pour émettre le jeton à usage unique et envoyer le mail via Mails à l'adresse **enregistrée** ; un échec de transport après insertion laisse un compte en attente. Le parcours existant de renvoi `POST /apiopen/auth/email-verification/request` permet de récupérer la situation sans remettre à zéro le mot de passe. La confirmation se fait par `POST /apiopen/auth/email-verification/complete`, qui consomme le jeton et persiste la confirmation dans une transaction DBAL commune.

`UserIdentityProvider` refuse désormais **l'authentification ainsi que la validité des sessions** tant que `email_verified_at` est nul. Cette règle s'applique aussi aux comptes existants non vérifiés : aucune connexion par simple possession de mot de passe. Le contexte BO est toujours rejeté. Tests : insertion/normalisation/Argon2id/doublons/limiteur SQLite, requêtes invalides, et contrôle réel de la connexion avant et après confirmation.

Les écrans App et la configuration HTTPS de `auth.app_verify_email_url` seront validés dans les passes correspondantes. Aucun compte App n'est vérifié lors de l'inscription ni du Setup BO. Les CT finaux restent nécessaires ; mail SMTP, CORS et migrations multi-SGBD n'ont pas encore été crash-testés sur une installation.

### Correction de tests (16/11/2026)

La réflexion du chemin Route s'effectue par l'argument de l'attribut (Symfony 8), pas via une méthode getPath inexistante sur l'attribut.

### Interface d'inscription du module Users (16/11/2026)

Users fournit désormais `app/src/routes/register/+page.svelte`, synchronisé vers `/register` par Tooling sur une installation App. Le formulaire envoie `POST /apiopen/users/register` au moyen du **client natif App** `api(...,{public:true})`, sans jeton ni cookie. La saisie confirme le mot de passe et applique les limites 12 à 1024 octets, validées une seconde fois côté serveur. Le message de succès est volontairement générique pour les comptes existants et les requêtes limitées.

Les libellés sont externalisés dans `app/src/lib/modules/users/registration.ts`, en FR/EN avec repli EN. Après inscription, l'utilisateur passe par `/verify-email` et `/login` (pages natives de l'App). Aucun compte non vérifié n'obtient de session App. Tests Vitest de la langue et des mots de passe inclus.

**Compatibilité des installations partielles :** l'ancien manifeste Users imposait `front` pour une simple page de ping. Or Users est nécessaire pour App, tandis que Front reste facultatif (`symsvel create-project --components=app`). Le scope `front` a donc été supprimé du manifeste pour ne pas rendre Front obligatoire sans raison ; Back, BO et App restent disponibles.

La CI Users ajoute un job indépendant qui assemble son écran dans le dépôt `symsvel-app/dev`, puis valide TypeScript/Svelte, Prettier, le build statique et Vitest. Cette validation ne remplace pas les crash-tests HTTP/SMTP/multi-SGBD locaux.

### Test d'intégration complet App sans navigateur (16/11/2026)

`AppRegistrationVerificationFlowTest` utilise les vrais services DBAL/ORM Auth, Users, Settings et Mails sur SQLite en mémoire. Il vérifie l'inscription avec réponse uniforme, l'émission d'un mail à l'adresse persistée, le refus de connexion avant confirmation, la confirmation à usage unique, la connexion, la vérification `/api/auth/me`, la rotation du refresh, la déconnexion et le rejet des anciens jetons. Un nouvel enregistrement du même e-mail ne doit modifier ni le compte ni les messages envoyés. Ce test n'utilise pas un serveur HTTP réel ni les domaines de déploiement ; il complète, mais ne remplace pas, les CT.

### Tests Playwright du formulaire d'inscription (16/11/2026)

Le test `app/tests/registration.e2e.ts` est copié dans l'App assemblée par le job CI Users. Chromium vérifie que le formulaire `/register` envoie une requête `/apiopen/users/register` sans Authorization, présente un accusé de réception uniforme et bloque localement les mots de passe discordants avant tout appel réseau. Le serveur est simulé dans ces deux scénarios ; le test de bout en bout PHP SQLite reste la preuve de l'intégration serveur, et les CT HTTP réels restent nécessaires.


### Confidentialité des réponses publiques lorsque SMTP échoue (16/11/2026)

Après insertion d'un compte, un échec du transport Mails ou de sa configuration ne doit **jamais** transformer `POST /apiopen/users/register` en réponse HTTP 500 propre aux seuls comptes nouvellement créés. Le contrôleur renvoie la même réponse `202 {"status":"accepted"}` que pour les doublons et quotas atteints ; il consigne l'exception dans les logs serveur, sans adresse dans le message applicatif. Le compte créé reste `email_verified_at = NULL` et ne peut pas se connecter ; il peut demander un nouveau lien via Auth après expiration du quota anti-abus.

Le test DBAL/ORM intégré `AppRegistrationVerificationFlowTest` simule une panne SMTP et vérifie la réponse uniforme sur les trois demandes publiques App : inscription Users, renvoi de confirmation Auth, et récupération du mot de passe Auth. Il assure également que l'inscription reste persistée mais non vérifiée. Cette vérification automatisée ne remplace pas les crash-tests SMTP, HTTP et multi-SGBD en projet assemblé. Les requêtes de confirmation restent distinctes de la réalisation du changement d'adresse e-mail, qui n'est pas encore implémenté.

### Confirmation App depuis le domaine Setup (16/11/2026)

Le test intégré `AppRegistrationVerificationFlowTest` utilise désormais les métadonnées `local_domain` du Setup pour construire le lien HTTPS `/verify-email`. Il ne configure plus `auth.app_verify_email_url` dans Settings. Le vrai service Auth `EmailVerificationUrlResolver` lit `.symsvel/project.json` à la racine du workspace, et ne consulte jamais le domaine d'une requête. Les quatre étapes inscription, confirmation, login et session restent exercées par le test, avec conservation des garanties SMTP et anti-énumération. Le domaine local doit être servi en HTTPS pour que le lien soit navigable. Vérifier la CI Users sur Auth/dev, puis le crash-test SMTP/HTTP XT.


## CRUD Users depuis le BO (16/11/2026)

`UserAdministration` porte les mutations de comptes depuis le BO, séparées du quota anti-abus de l'inscription anonyme. La création conserve un hash Argon2id, `email_verified_at = NULL` et `enabled = true`, puis Auth tente d'envoyer la confirmation. Le contrôleur protégé `BoUsersController` expose `GET/POST /apibo/users`, `PATCH/DELETE /apibo/users/{id}` avec les ACL `users:list/create/update/delete` fournies par `BoAccessGate` dans ACLs (implémentation Admins). Le BO peut modifier l'adresse et l'activation ; un changement d'adresse annule sa confirmation et toutes les sessions App, puis déclenche une nouvelle confirmation. La suppression révoque les sessions et efface les jetons de confirmation/récupération dans une transaction commune. Les réponses ne contiennent pas de hash ni de secrets ; un envoi SMTP impossible est journalisé et visible seulement par `confirmation_sent=false` pour cet administrateur authentifié.

Les éventuels rôles Users/App restent hors de ce CRUD (aucun rôle User dédié dans cette entité). Les tests/CI et le crash-test XT restent obligatoires.

### Écran BO Users (16/11/2026)

La route BO `/users` consomme la nouvelle API via `boApi` et contrôle `currentBo` avant affichage. Elle fournit la création avec mot de passe initial, la liste, l'édition de l'adresse ou du statut, et la suppression confirmée. Les nouveaux comptes restent non vérifiés et l'UI indique les échecs d'envoi de confirmation, sans exposer d'exception SMTP. La limite du mot de passe est de 12 à 1024 octets et aucune session App n'est créée par le BO. Les textes sont externalisés en FR/EN avec tests Vitest dans `bo/tests/users.test.ts` ; CI d'assemblage et CT local requis.

### Indicateur de mot de passe sur App Register et BO Users (16/11/2026)

Les formulaires de création importent `passwordStrength()` depuis les clients App et BO natifs, affichent un indicateur progressif et les limites exactes validées par le serveur (12 à 1024 octets UTF-8, pas de NUL). Le score indique la diversité, sans imposer une nouvelle règle de composition. Les messages sont traduits dans les modules, et les contrôles finaux existants restent appliqués avant POST. L'attribut HTML `minlength=12` a été retiré car il comptait les caractères JS et rejetait certains mots de passe Unicode pourtant valides en octets. CI assemblées et CT navigateur requis.

### Intégrité des liens lors d'un changement d'adresse (16/11/2026)

Le service `UserAdministration` supprime, dans la même transaction DBAL que le changement d'adresse, les jetons App de confirmation et de récupération de mot de passe encore associés au compte. Ils ne peuvent ainsi pas être utilisés après une modification, même si l'ancienne adresse est réattribuée plus tard. Les sessions restent toutes révoquées et `email_verified_at` repasse à `NULL`. `UserAdministrationTest` utilise les vraies tables Auth en SQLite pour vérifier création Argon2id, absence de vérification implicite, nettoyage et suppression. CI et CT XT requis.

### Transactions uniques Auth / Users (16/11/2026)

Les mutations BO de rôle, d'état, d'adresse ou de suppression utilisent désormais `TokenSessionRevoker::revokeWith()` comme **unique propriétaire de transaction** : modification du compte et révocation des sessions dans le même `DbalTokenStore`. Cela évite une transaction DBAL extérieure au verrou SQLite du TokenStore, tout en conservant le rollback sur erreur et les contrôles ACL. Le contrat public `revokeAll()` demeure inchangé. Les crash-tests sur les quatre moteurs et la CI de l'assemblage sont nécessaires avant clôture.

### Déclaration de navigation BO (16/11/2026)

Le module fournit `bo/src/lib/modules/users/navigation.ts`, qui décrit sa page `/users` avec libellés FR/EN et sa permission `users:list`. Le dashboard du BO hôte importe les déclarations des modules effectivement installés ; il n'affiche cette entrée que si `GET /apibo/users` réussit via `boApi`, ce qui vérifie le droit côté PHP avant toute navigation. Aucune route Symfony centrale ni règle d'accès Svelte parallèle n'est créée. Le test `bo/tests/users.test.ts` valide la déclaration, et la CI de l'assemblage BO doit confirmer l'import. CT XT après mise à jour du BO et des modules.


## Coque BO partagée (16/11/2026)

La page /users conserve uniquement ses formulaires,
tableaux et appels `boApi`. La session, la sidebar, la topbar et la
navigation active sont gérées par le layout hôte de `symsvel-bo`.
La route générée par Tooling reste inchangée et les ACL restent dans les
contrôleurs PHP. Voir `symsvel-bo/docs/bo-ui.md`.


## Composants génériques SymSvel BO (16/11/2026)

Les écrans réutilisent maintenant `Button` (primaire et secondaire) et
`Alert` (succès et erreur) du BO hôte via
`src/lib/components/`. La liste des utilisateurs avec édition en ligne conserve le tableau HTML natif, adapté aux formulaires intégrés.
Les modules fournissent les libellés, états, callbacks et appels `boApi`.
Aucune logique d'ACL n'est déplacée vers les composants.
Voir `symsvel-bo/docs/bo-ui.md`.


## Compatibilité des balises Svelte (16/11/2026)

L'indicateur natif de robustesse du mot de passe utilise la balise HTML non vide
`<meter></meter>`. Une balise autofermante `<meter />` génère un avertissement
Svelte 5 et est interdite dans les routes BO. Le changement ne modifie
ni la validation du mot de passe ni l'API.


## Invitations BO des utilisateurs App (16/11/2026)

Le formulaire BO ne choisit plus de mot de passe pour autrui :
`POST /apibo/users` accepte `email` et `locale`, crée une identité
non vérifiée avec un hash Argon2id aléatoire inaccessible, puis Auth envoie
un mail d'invitation avec jeton séparé et lien de création du vrai mot de passe.
Le frontend ne transmet jamais de mot de passe initial à l'administrateur.
La réponse `invitation_sent` indique un éventuel échec de transport sans
supprimer silencieusement le compte créé.

`POST /apibo/users/{id}/invitations/resend` exige l'ACL BO `users:update`
et une identité active non vérifiée ; il renvoie le lien au mail stocké,
jamais à une adresse fournie par le navigateur. `UserInvitationIdentity`
fournit le contrat optionnel d'Auth et réutilise les écritures transactionnelles
de `UserPasswordResetIdentity` pour confirmer l'email puis remplacer le hash.
Une ancienne adresse invalide automatiquement les jetons App lors de la
modification du compte ; la suppression purge également ces jetons.

L'inscription autonome `POST /apiopen/users/register` et la récupération
de mot de passe des utilisateurs déjà vérifiés restent inchangées.
Le provider App et le mot de passe final demeurent indépendants du BO.
Les CI, l'assemblage Svelte et les CT XT SMTP et multi-SGBD sont requis.


### Écran App d'activation par invitation (16/11/2026)

La route module `app/src/routes/activate/+page.svelte`, synchronisée
vers `/activate`, accepte un jeton opaque de 43 caractères reçu par
e-mail. Elle le retire immédiatement de l'historique de navigation,
impose le mot de passe choisi et sa confirmation (12 à 1024 octets),
puis appelle `POST /apiopen/auth/invitation/complete` sans session.
L'API Auth et Users assurent une consommation unique et la confirmation
simultanée de l'adresse. Le formulaire efface le secret et les mots de
passe après succès. Le login App reste distinct ; aucune session
n'est créée silencieusement. Les textes FR/EN et la validation cliente
sont testés dans `app/tests/invitation.test.ts`.


### UX BO : modal et tableau paginé (16/11/2026)

L'écran Users utilise `Modal` et `DataTable` du BO hôte. La création
ne demande que l'email et envoie une invitation à usage unique. Le mot de
passe n'est jamais choisi par l'administrateur ; l'utilisateur le définit
dans l'App. L'édition est également présentée en modal ; la liste offre
recherche, tri et pagination 10/20/50/100, ainsi que le renvoi du mail pour
un compte actif dont l'adresse n'est pas encore confirmée.

Comme le contrat GET actuel contient au plus 200 lignes, cette pagination
s'exécute côté client comme dans XCore et ne doit pas être confondue avec
une pagination serveur complète. CI et CT XT nécessaires avant validation.


### Nettoyage transactionnel des invitations (16/11/2026)

Les invitations App utilisent une table dédiée. Les changements d'adresse
et la suppression d'un User purgent explicitement les anciens jetons dans
la même transaction que la mutation. Le test d'intégration crée le schéma
Auth correspondant et vérifie que les anciens liens ne subsistent pas.


### Intégration Auth/Users de l'activation App (16/11/2026)

Le test `UserInvitationActivationTest` utilise un vrai adapter Users et les
services Auth DBAL sur SQLite : refus d'une adresse modifiée, consommation
transactionnelle, vérification de l'adresse et mot de passe Argon2id choisi
par l'utilisateur, puis refus de réutilisation du jeton. Pas de serveur SMTP
dans ce test ; le crash-test de livraison reste à réaliser.


### Changement d'adresse avant activation (16/11/2026)

Quand le BO modifie l'email d'un compte **encore non vérifié**, la nouvelle
adresse reçoit un lien d'invitation App lui permettant de créer le mot de
passe. Un compte auparavant vérifié conserve son parcours de simple
reconfirmation d'adresse. Une désactivation n'émet pas d'invitation
supplémentaire. Les anciens jetons sont purgés pendant la mutation.


## Déclaration des permissions au registre ACLs (16/11/2026)

Le module fournit désormais `UsersPermissionProvider` avec le tag
`symsvel.acls.permission_provider`. Le catalogue expose uniquement les
actions BO réelles, sans duplications dans le Core ou dans ACLs. Le runtime
conserve les contrôles `BoAccessGate` déjà en place ; la déclaration
n'accorde aucun droit automatiquement. Pas de migration ni de changement
sur les routes. CI et CT XT requis.

## Préférence de langue ISO des comptes (17/11/2026)

L'entité User possède un champ `language` nullable de quatre caractères maximum, normalisé en minuscules et limité aux codes ISO alphabétiques de 2 à 4 lettres. Une migration additive Doctrine Schema (`Version20261117000002`) ajoute cette colonne à `symsvel_users` sans clé étrangère ni association Doctrine vers le catalogue natif Languages. Les comptes existants gardent `NULL` ; l'absence de préférence doit être interprétée par le parcours comme un repli vers la langue principale du site, pas comme un code inventé par migration.

**Contrat fonctionnel à terminer :** les créations et modifications doivent valider le code parmi les langues actives exposées par Languages ; si une seule langue est active, masquer le dropdown et imposer côté serveur la langue principale du site. Avec plusieurs langues actives, afficher le sélecteur et persister le code ISO choisi. Pour le premier administrateur, initialiser depuis la langue du navigateur pendant le Setup, sans lecture préalable du catalogue en BDD. Ne pas confondre `language` (préférence du compte) et `locale` (langue d'envoi d'un e-mail).

**État au 17/11 :** le schéma, l'entité, le contrat de validation de Languages, les API BO, les écrans de création/modification et les premiers tests sont reliés sur `dev`. Les codes ISO sont exposés dans les listes et persistés dans les opérations BO, sans FK. Avec une seule langue active, aucun dropdown n'est affiché et le serveur impose la langue principale ; en cas d'indisponibilité du catalogue, les écrans bloquent volontairement la création/modification plutôt que de deviner une langue. La préférence du premier administrateur provient directement d'`Accept-Language` au Setup sans lecture du catalogue. CI, scénario App autonome, état initial de la langue principale du site et crash-tests restent à valider avant clôture.

## Fallback français des libellés d'interface (17/11/2026)

Les libellés intégrés de l'interface sont sélectionnés à partir de la langue d'interface (code ISO du navigateur ou du compte). Lorsque la locale n'a pas de dictionnaire intégré, les libellés français sont utilisés ; l'anglais reste disponible explicitement pour `en`. Le fallback ne modifie ni la langue ISO du site ni celle du compte et n'impose pas l'existence de traductions avant l'installation. Le repli doit être réalisé à la clé lors de l'introduction des dictionnaires dynamiques ; l'éditeur BO des traductions et le chargement fichier/BDD ne sont pas fournis par cette seule correction.

Vérifications : tests de sélection FR/EN/autres locales et tests de build/CI. La validation finale nécessite les crash-tests locaux sur le parcours Setup, BO et App.

## Alignement du CT App sur Auth/Settings/Languages (17/11/2026)

Le test d'intégration `AppRegistrationVerificationFlowTest` ne configure plus la clé supprimée `auth.app_reset_url`. Il injecte `AuthPageUrls` avec un domaine de projet explicitement fiable (`example.test`), partagé par les résolveurs des liens de confirmation et de réinitialisation ; la fixture ne crée plus de `project.json` privé temporaire pour produire des URL. Le catalogue Settings réel déclare `languages.primary_language=fr` et `mails.transport=mailpit` avant les parcours ; `LanguageCatalog` consomme ce `SettingManager` réel, qui est `final` et non simulable par PHPUnit. Le parcours continue à vérifier l'URL de confirmation App et le code ISO du compte créé.

Aucun contrat runtime n'est modifié. Les tests automatisés et la CI doivent confirmer cette mise à jour, puis le CT utilisateur validera le parcours complet.

### Correctif Playwright App et jauge HTML (17/11/2026)

Les deux tests `app/tests/registration.e2e.ts` interceptent désormais aussi `GET /apiopen/languages/account-options` et renvoient une unique langue active `en` avec `primary: true`. L'écran masque normalement le sélecteur lorsqu'une seule langue est active, et désactive le bouton tant que le catalogue de langues n'est pas chargé. Sans réponse simulée de cette API, Playwright attendait l'activation du bouton jusqu'au timeout ; la fixture couvre maintenant la dépendance déclarée et vérifie que le POST de création transmet `language: "en"`, distinct de la locale de mail `locale: "en"`. Les règles réelles de validation des langues restent côté PHP.

La jauge de robustesse de l'inscription utilise `<meter></meter>` au lieu d'une balise autofermante, conformément au parseur Svelte 5. Ces corrections sont ciblées sur l'assemblage App et n'ajoutent aucun service de test dans le runtime. Validation CI Playwright et CT navigateur nécessaires.

### Réservation de la version de migration Users (17/11/2026)

La migration ajoutant `symsvel_users.language` porte désormais `Version20261117000002`, car `Version20261117000001` était déjà utilisée par Admins pour `symsvel_admins.language`. Le compilateur des migrations de modules écrit toutes les versions dans le répertoire commun `backend/migrations` et ne peut accepter deux classes `DoctrineMigrations` identiques. L'inventaire global des versions réservées est maintenu dans le dépôt Tooling, sous `docs/modules/migration-versions.md`. Cette rectification intervient pendant le cycle de développement sur `dev`, avant validation du CT vierge ; ne pas renommer une migration déjà exécutée et enregistrée dans un projet existant sans procédure de compatibilité spécifique.


## Dictionnaires BO/App (18/11/2026)

Users fournit `bo/src/lib/translations/<lang>.ts` et `app/src/lib/translations/<lang>.ts`, comprenant `registration.*` et `activation.*` pour les comptes App. Les clés publiques sont `bo.users.*` et `app.users.*`; les tableaux de robustesse utilisent des feuilles numériques. Tooling effectue la copie et Languages la persistance des défauts après migrations, sans écraser les traductions éditées. Tests, CI et CT XT obligatoires.

### Design System BO HP, normalisation des écrans Users (19/11/2026)

Le BO Users réutilise `DataTable`, `Pagination`, `Modal`, `Button` et `Alert` du BO hôte. Les choix de langue pour la création et la modification d'un utilisateur, ainsi que l'état actif/inactif, reposent désormais sur le Dropdown commun, avec les options de l'API Languages et les drapeaux explicitement associés par `languageFlag`. La valeur d'état conserve son type booléen (conversion `value === '1'`) avant envoi au backend.

Les surfaces, bordures, formulaires, textes secondaires et focus utilisent les jetons CSS `--bo-*` pour clair/sombre, sans ajouter de thème local. Les invitations et modifications conservent leurs appels API asynchrones, leurs règles métier et ACL, sans rechargement de page. CI d'assemblage du BO et CT XT requis pour la validation fonctionnelle et visuelle.

Le Dropdown commun ne fournit pas de validation HTML `required` implicite comme `<select>` : les boutons des formulaires de création/modification conservent explicitement le blocage tant que la langue obligatoire n'est pas choisie (en contexte multilingue). Les contrôles d'entrée serveur restent inchangés.

## Profil personnel App (19/11/2026)

`GET /api/users/profile` renvoie uniquement la fiche du compte lié au
Bearer Auth de **contexte app** : id, email, langue et confirmation de la
boîte. `PATCH /api/users/profile` accepte uniquement la langue active
demandée, validée par Languages. Aucune cible fournie par le navigateur :
le compte est résolu exclusivement par le token valide. Modifier les
droits, un ID tiers, l'état actif ou l'email via ce chemin est refusé.

Le profil ne retourne jamais le hash de mot de passe, ni les tokens.
Le changement d'email doit suivre la confirmation sécurisée de nouvelle
boîte ; un changement de mot de passe s'appuiera sur le parcours Auth,
et non sur une mise à jour directe du hash via l'API de profil. La
page App, les tests HTTP de contexte et les CT utilisateur sont nécessaires
avant clôture de ce chantier.

## Écran Profil App (19/11/2026)

Le module Users fournit la route Svelte `/profile` dans le scope App.
L'accès utilise `appApi` (session Auth en mémoire) et ne tente jamais de
lire les tokens du navigateur depuis le module. Les langues disponibles
proviennent du catalogue public Languages, et le compte est modifié par
`PATCH /api/users/profile` sans rechargement de page.

Le profil affiche l'adresse et l'état de vérification en lecture seule,
avec un lien vers le parcours Auth existant de récupération du mot de
passe. Aucune modification directe d'adresse ou de hash de mot de passe
n'est ajoutée. En cas de session expirée, le client retourne à la connexion.
La route est accessible depuis le dashboard App et conserve le shell
commun du layout authentifié. Textes déclarés dans
`app/src/lib/translations/{fr,en}.ts`.

La CI et un CT après assemblage App/Users/Auth/Languages sont exigés,
notamment pour la politique de session éphémère App lors des navigations.

### Test des routes de profil (19/11/2026)

Les routes déclarées par attributs Symfony sont vérifiées via
`ReflectionAttribute::getArguments()`. Elles ne sont pas des instances
`Symfony\\Component\\Routing\\Route` et n'exposent donc pas les getters
des objets du routeur. Correction du test sans changement du contrat
HTTP ni relâchement des contrôles d'identité.

## Modification de son mot de passe (19/11/2026)

`POST /api/users/profile/password` permet au compte courant de remplacer
son mot de passe. Le Bearer authentifié détermine le contexte et l'ID ;
aucun ACL de gestion d'autres comptes n'est exigé, y compris pour ROLE_DEV.
Le client fournit `current_password` et `new_password` (12 à 1024 caractères)
avec preuve du mot de passe existant. Les erreurs ne divulguent pas le hash.
Le nouveau hash Argon2id est écrit par comparaison conditionnelle de
l'ancien hash, sous transaction `TokenSessionRevoker::revokeWith` avec
révocation des access/refresh du compte. L'interface doit alors revenir
à la connexion. Si une mise à jour concurrente invalide l'ancien hash,
l'opération est annulée sans révoquer les sessions.

Les restrictions sur la suppression du dernier ROLE_DEV ou administrateur
ne concernent pas cette opération personnelle. CI et CT de reconnexion
avec l'ancien / nouveau mot de passe restent requis.

### Formulaire de modification du mot de passe (19/11/2026)

Le profil comporte trois champs : mot de passe actuel, nouveau mot de
passe et confirmation. Il refuse localement la discordance et impose
au moins douze caractères. La modification est envoyée à l'API
personnelle, jamais à l'API de gestion des comptes d'autres personnes.
Après un succès, l'application ferme la session locale et revient à
la connexion (les tokens du compte sont révoqués par Auth).
La préférence linguistique reste disponible sans bloquer les autres
formulaires lorsque seule la langue principale est active.

## Changement d'e-mail : confirmation du nouveau destinataire (19/11/2026)

La route authentifiée `POST /api/users/profile/email-change`
accepte le mot de passe actuel, l'adresse demandée et la locale.
Le compte cible est celui du Bearer, jamais un identifiant de requête.
Le contrôleur vérifie le mot de passe avant de demander à Auth la
création d'un jeton de confirmation expédié à la nouvelle adresse.
**L'adresse actuelle et les sessions restent valides durant l'attente.**

Le propriétaire `UserProfileEmailOwner` valide la consommation en contexte
`app`, l'ancien e-mail par empreinte SHA-256, le statut actif
et l'unicité en base avant de remplacer le champ `email`. Auth
orchestre la transaction atomique, la consommation du lien et la
révocation des sessions. Les règles du dernier rôle DEV ou dernier
admin concernent la suppression, jamais le changement d'email personnel.

La migration jeton appartient au module Auth, pas aux tables Admins/Users.
L'écran doit suivre le lien reçu, puis obliger une reconnexion.
CI, tests de changement d'adresse concurrent, multi-SGBD et CT XT requis.

### Formulaire de changement d'adresse et confirmation (19/11/2026)

Depuis le profil, l'utilisateur saisit la nouvelle adresse et son mot
de passe actuel. Un POST authentifié vers
`/api/users/profile/email-change`
déclenche l'envoi du lien à la nouvelle boîte, sans changer l'ancienne
adresse. La page publique Svelte `/verify-email-change` consomme le
jeton Auth de contexte App ; elle retire immédiatement le
secret de l'URL via `history.replaceState`, utilise une requête publique
sans credentials, puis invite à une nouvelle connexion. La politique
`Referrer-Policy` de la page interdit toute fuite via Referer.

L'écran utilise le Design System du scope, les dictionnaires des modules
et affiche les erreurs d'envoi, d'identifiants ou de lien expiré. L'envoi
de mail exige un transport Mails configuré ; aucune réponse HTTP 202
ne doit être considérée comme preuve de délivrabilité. CT XT avec Mailpit
et confirmation sur le domaine réel requis.

### Test propriétaire d'email (19/11/2026)

`UserProfileEmailOwnerTest` utilise SQLite DBAL pour vérifier qu'un
changement d'adresse n'accepte ni mauvais contexte Auth ni empreinte
d'ancien e-mail périmée. Le propriétaire ne modifie que l'identité
active, vérifiée et ciblée par le jeton. Les propriétés de l'autre
compte et son adresse demeurent inchangées.

### Couverture des routes et des formulaires profil (19/11/2026)

Les tests reflètent les quatre routes de profil personnel : lecture, langue,
changement de mot de passe et demande de confirmation d'e-mail.
Les tests App vérifient la présence des deux formulaires,
l'absence de cible administrative arbitraire, la fermeture de la session
après changement de mot de passe et le nettoyage du jeton de confirmation
dans l'URL. Les tests de rendu et de délivrance restent à confirmer en
CI puis sur XT.

### Indépendance du profil et du catalogue Languages (19/11/2026)

Le chargement du compte personnel n'est plus couplé par `Promise.all`
à la récupération des langues disponibles. Si Languages est indisponible,
la lecture du profil et les formulaires de modification d'e-mail et de
mot de passe restent accessibles. Le choix linguistique seul est désactivé,
et le bouton de sauvegarde des langues n'est pas affiché si aucune
alternative active n'existe. Ce comportement évite de bloquer toute
l'identité personnelle pour une simple préférence optionnelle.

### Boutons sémantiques BO (19/11/2026)

Suppression rouge, création et édition validées en vert ; les permissions et les comptes restent inchangés.
Les variantes sémantiques sont fournies par Button et DataTable dans
le Design System BO. Le bouton désactivé demeure gris et lisible.
Contrôle visuel clair/sombre et CI requis.

## Branding et sécurité

Les écrans du module lisent le nom public avec `getProjectBrand()` du composant hôte BO/App et affichent `$brandName`. Le layout effectue la requête ; le module ne crée ni état de branding ni requête indépendante. Le nom de repli est géré par l'hôte. L'intégration au composant hôte est vérifiée par la QA ; le CT doit vérifier les en-têtes et titres avec un nom de projet personnalisé. La QA PHP exécute également `composer audit --locked` après installation, sans exclusion d'avis.

## Politique des nouveaux mots de passe

L'inscription App et la modification du mot de passe dans le profil appliquent `Auth\\Identity\\NewPasswordPolicy` avant création ou changement du hash. L'activation par invitation reste validée dans Auth. Les trois écrans utilisent le composant `PasswordFeedback` de l'hôte App et la même fonction `passwordStrength`. Cinq critères réactifs, force indicative, FR/EN ; 12 caractères Unicode minimum, majuscule, minuscule, chiffre et symbole ou ponctuation, plafond de 1024 octets UTF-8, sans NUL. Aucun changement de la vérification des anciens identifiants. Les tests de parcours et CT sont requis avant release.


## Présentation du profil App

Le profil est rendu dans le shell hôte, sans `auth-shell` imbriqué. Deux panneaux indépendants (compte et adresse, mot de passe) se placent côte à côte ou s’empilent selon la largeur disponible. Le catalogue public `/apiopen/languages` respecte le paramètre `languages.multilingual` ; le formulaire de langue n’apparaît que si plusieurs langues sont proposées. Les règles d’inscription et de confirmation d’adresse restent inchangées.

## Dernière connexion App (27/11/2026)

Migration Schema additive `Version20261127134501` : `symsvel_users.last_login`, date UTC nullable ; la déclaration ORM correspond au schéma. Les comptes existants et jamais connectés gardent NULL ; GDPR utilisera `created_at` en repli avec préavis complet. `UserLastLoginListener` consomme le tag Auth `symsvel.auth.session_issued_listener` uniquement pour App. Il enregistre la date après émission initiale de la session, dans la transaction DBAL partagée d'Auth, jamais lors d'un échec de connexion, d'un challenge refusé ou d'un refresh. Il verrouille et revérifie le compte actif à e-mail confirmé ; le timestamp ne recule jamais. Une exception annule l'émission. Les Admins ne sont pas concernés. Aucun traitement d'inactivité ni suppression dans Users à ce stade. Les tests SQLite réels couvrent la migration, l'isolation BO, le refus des comptes invalides, la monotonie et le rollback des tokens et de la date. CT multi-SGBD à réaliser. Composer cible Auth dev-dev, qui contient la PR #5 mergée sur dev ; remplacer cette contrainte par la release Auth compatible avant promotion stable.

## Neutralisation native Users (28/11/2026)

Migration additive anonymized_at, mapping ORM et identité inactive irréversible pour les API ordinaires. UserAdministration refuse édition et suppression d'une identité neutralisée, y compris si une neutralisation intervient entre lecture et écriture. Le listing BO expose anonymized_at. Le service interne UserAnonymization (non enregistré ni appelé automatiquement à ce stade) verrouille le compte dans la transaction Auth, vérifie l'adresse et la référence d'activité attendues, refuse les sessions encore actives, exige une autorisation transactionnelle explicite du futur orchestrateur GDPR, neutralise email (anonymous-ID-suffixe aléatoire@example.invalid), mot de passe Argon2id aléatoire inconnu, statut, langue, dernière connexion et confirmation, conserve l'ID et created_at, supprime les jetons natifs App et les changements de boîte mail en attente. Aucun Admin affecté. Le callback doit revalider le préavis et les contraintes intermodules et assurer les actions propriétaires sur la même connexion ; pas d'effets externes. Un conflit ou une erreur provoque rollback. Le marqueur n'est pas réversible ; une nouvelle inscription de l'ancienne adresse crée une autre identité. Aucun traitement automatique ni suppression physique GDPR déclenché ; le raccordement du plan intermodules, l'UI BO, les accès concurrentiels résiduels des profils/jetons, les autres modules propriétaires et les CT sur les quatre SGBD restent à valider. Les tests SQLite vérifient refus, neutralisation et impossibilité d'édition/suppression native. Ne pas appeler le service seul comme une garantie d'effacement complet.

## Lecture des candidats à l'inactivité (28/11/2026)

`InactiveUsers` est un service Users en lecture seule. Le coordinateur fixe l'ID maximal au début de la passe, fournit une borne d'activité conservatrice et parcourt par ID croissant, sans pagination OFFSET. La référence est last_login ou created_at ; les identités neutralisées et les sessions App encore actives (access ou refresh non consommé, non révoqué et non expiré) sont écartées. Les comptes jamais connectés et désactivés restent candidats ; le statut de vérification de boîte est exposé au coordinateur, sans autoriser d'envoi ou d'effacement. Le cutoff est strictement inférieur à la borne, le moteur GDPR doit calculer la date exacte et revalider le compte sous verrou avant toute opération. La limite par lot est bornée à 1000 ; aucun cron, envoi ou traitement destructif n'est introduit. Tests SQLite : fallback création, activité récente, session active, compte neutralisé et fenêtre ID stable. CT multi-SGBD et intégration GDPR restent requis.

## Opération physique du propriétaire Users (28/11/2026)

UserAnonymization::deleteInactive est une opération interne distincte, partageant les mêmes verrous, contrôle de l'activité et de l'adresse, exclusion des sessions actives et autorisation transactionnelle obligatoire que anonymize. Elle refuse une identité déjà neutralisée, supprime les jetons App et retire la ligne uniquement si le coordinateur a explicitement autorisé la suppression physique. Le callback doit revalider le mode GDPR, le préavis confirmé et les contraintes/protections de tous les modules propriétaires sur la connexion commune ; une FK RESTRICT non résolue provoque un rollback y compris des actions du callback. Aucun mode par défaut, aucune modification de l'API BO delete existante ni de cron dans cette passe. Tests SQLite : session active, activité différente, refus explicite, suppression et rollback des données d'extension. Le plan intermodules, le verrou purge_locked et les CT réels restent indispensables avant de raccorder ce service. Ne jamais utiliser un callback inconditionnel en production.

## Protection des identités conservées (28/11/2026)

Le domaine réservé example.invalid ne peut plus être utilisé lors d'une création, inscription, invitation, modification BO ou confirmation d'une nouvelle adresse App ; la neutralisation interne conserve son accès SQL dédié. Le profil App écrit la langue via une mise à jour conditionnelle sur le compte actif non neutralisé, plutôt que par flush ORM d'une entité potentiellement obsolète ; une écriture identique (rowcount zéro selon le SGBD) reste acceptable si le compte est encore actif. L'entité interdit aussi setLanguage sur un compte neutralisé. Le BO distingue Neutralisé de Désactivé et désactive édition, renvoi et suppression ; l'API reste l'autorité. Traductions FR/EN, tests PHP et BO. Les droits d'effacement manuels des comptes non neutralisés et les obligations des modules restent à intégrer au coordinateur GDPR ; aucune commande destructive activée.

## Raccordement natif à GDPR

`UserRetentionOwner` adapte les candidats et les opérations de neutralisation/suppression au contrat optionnel `AccountRetentionOwner`. Le bundle enregistre le service uniquement si le contrat GDPR est disponible. Le package GDPR est une dépendance de test sur la branche de travail, pas une dépendance runtime Users. Users reste propriétaire de son identité ; Auth possède ses données de sécurité et ses contributeurs (dont 2FA). Le verrou `lockActive` relit l'identité persistée dans la transaction de connexion, avant émission de session ou création/consommation de challenge. Les opérations d'effacement restent soumises au callback du coordinateur et à la même transaction. Tests d'intégration : sélection bornée, neutralisation, rollback d'un contributeur, garde d'identité et enregistrement conditionnel. Aucun accès GDPR direct aux tables Users ou Auth.

La branche dev déclare aussi Settings `dev-dev` explicitement, requis par le contrat GDPR testé. La politique de stabilité Composer reste inchangée.

Le propriétaire expose aussi `AccountRetentionInspector` pour le nettoyage des préavis : consultation de l'identité même si elle est récemment active, null uniquement si absente ou neutralisée. Le mode verrouillé garde la transaction de lecture jusqu'à la fin du callback GDPR ; le dry-run ne verrouille ni ne modifie les lignes. Tests de présence, transaction et neutralisation.

Le contrat GDPR testé par Users est désormais celui de la branche `dev-dev` intégrée. Aucun lien runtime Composer supplémentaire n'est créé.

## Profil par onglets (28/11/2026)

Le profil App sépare les informations personnelles et la sécurité. L'onglet Consentements apparaît si le composant `ConsentOutlet.svelte` de GDPR est synchronisé ; il ne crée aucun service de consentement ou stockage Users. Le runtime unique GDPR fournit le formulaire au travers du contexte du layout App. Navigation accessible par liens et paramètre `tab`, choix navigateur/scope, sans association à l'identité. Les modifications email et mot de passe conservent leurs API et contrôles. Tests navigateur des onglets et du parcours avec/sans GDPR ; mettre à jour App avant les modules.

## Gestion des consentements dans le profil (29/11/2026)

L'onglet Consentements demande explicitement le mode profile à l'outlet GDPR facultatif. Les accords et les finalités non autorisées sont séparés et chaque accord expose sa date enregistrée et l'action de retrait ou d'acceptation. Le lien légal reste secondaire, le retour Dashboard redondant avec le menu est supprimé sur le profil entier. Users ne persiste aucun consentement ; le runtime GDPR et le navigateur restent seuls propriétaires des choix. Le CT assemble deux finalités, vérifie la date conservée après action sur l'autre, l'absence de bandeau flottant et la navigation interne. La CI assemble GDPR depuis dev (PR GDPR #2 intégrée).

## Rechargement du profil App (29/11/2026)

Les CT navigateur assemblés utilisent désormais le transport navigateur App par cookie HttpOnly. Ils vérifient le refresh sans secret dans le JSON, la conservation du profil et de l'onglet Consentements après reload, et la persistance distincte des choix GDPR. Aucun changement métier Users. La CI assemble App depuis la branche dev intégrant le transport navigateur.

## English interface fallback (2026-11-29)

Native French and English copy follows the requested normalized language, with English for unsupported locales. Module-owned dictionary keys and generated project overrides keep their existing priority. No account preference, consent, API error code, permission or database value changes. Profile and registration presentation tests cover unsupported or absent locales. Local CT is required.

## Confirmation du mot de passe pour une action sensible App

UserIdentityProvider implémente AppPasswordConfirmation (contrat Auth PR #7). Le mot de passe est vérifié par password_verify contre le hash réellement persisté, uniquement dans une transaction partagée après verrou du compte App actif, confirmé et non neutralisé. Lecture verrouillée hors identity map Doctrine, pas de preuve réutilisable, pas de création de session, pas de champ spécifique à Google ou Meta, pas de migration. Aucun changement du parcours de connexion. Tests SQLite : absence de transaction, mauvais contexte, compte absent, mot de passe erroné ou remplacé, compte désactivé/non confirmé/neutralisé et absence de consultation ORM. Le service Auth reste propriétaire du quota, de la session et de la vérification du facteur. La CI utilise désormais le contrat Auth intégré sur `dev-dev`, sans alias racine ni déclencheur de branche feature. Intégration par avance rapide de `dev`, sans seconde PR ; la PR Users dev vers main reste en draft jusqu'aux CT. Validation multi-SGBD et parcours assemblé Google à compléter.

## Extensions facultatives de sécurité App

Le profil Users découvre les composants `ProfileSecurity.svelte` des modules synchronisés, via un glob statique. Chaque composant reçoit `language: string`, est monté uniquement dans l’onglet Sécurité d’un profil chargé et possède ses propres opérations et contrôles serveur. Aucun import obligatoire d’un fournisseur. Sans extension, le profil natif reste inchangé. Ce contrat est intégré sur `dev` ; la PR dev vers main reste en draft, sans merge sur main avant les CT.

### Integrated App security extensions (EN)

Users implements Auth's `AppPasswordConfirmation` against the current persisted password hash, inside the shared transaction and under the active App account lock. No provider-specific data, new session or migration is introduced. The profile discovers optional assembled `ProfileSecurity.svelte` outlets only on the security tab, passes the selected language and remains unchanged when no outlet is installed. Each provider owns its translations and server-side authorization. QA uses the integrated Auth `dev-dev` contract without a feature-branch alias. Multi-database qualification and assembled OAuth crash tests remain required.

## Distinction des credentials Users / Users credential states (2026-12-01)

FR : le CT Choralys a identifié le renvoi d'une invitation BO pour une inscription App ordinaire, puis l'impossibilité de reconnaître un compte Google sans mot de passe. Sans migration, `password_hash` contient soit un hash Argon2id, soit le marqueur non authentifiable `!INVITATION_PENDING!` (invitation BO), soit `!EXTERNAL_PASSWORD_PENDING!` (inscription externe). Le propriétaire Users fournit createExternal uniquement dans une transaction possédée par le fournisseur ; celui-ci doit confirmer la boîte autoritativement et associer l'identité avant commit. Aucun hash aléatoire ni fusion par email. Le jeton d'invitation ne peut activer que le marqueur invitation : update atomique du hash et de la confirmation. Le parcours de vérification email ordinaire exclut ce marqueur. La récupération exige une boîte confirmée et ne peut remplacer une invitation. BO renvoie l'invitation ou la vérification selon l'état persisté, sans exposer de hash ; la réponse profil expose uniquement has_local_password. Les comptes existants aux hashes Argon2id ne sont pas classifiés a posteriori : impossible de distinguer de manière fiable hash choisi et hash aléatoire. Une ancienne invitation sans marqueur doit être réorientée vers vérification de boîte puis récupération native du mot de passe ; ne pas convertir ou écraser les hashes historiques. Aucun schéma modifié.

EN: Choralys exposed BO invitations sent to ordinary App signups and an indistinguishable Google-only account. Without a migration, password_hash holds an Argon2id hash or a non-authenticating invitation/external marker. Users owns createExternal, requiring the provider transaction, authoritative mailbox proof and identity attachment before commit. Invitation activation atomically updates only an actual invitation marker; normal email verification cannot activate it. Recovery requires a verified mailbox and cannot replace an invitation. BO resend selects the persisted flow, and profile exposes only has_local_password, never a hash. Existing Argon2id hashes are not guessed or rewritten. Legacy pending invitations without a marker use ordinary mailbox verification then native password recovery. No schema change. CI and fresh CT are required.

## Définition du mot de passe depuis le profil / Set password from profile (2026-12-01)

FR : le profil lit le booléen has_local_password. Sans hash local, Sécurité affiche « Définir mon mot de passe » et demande un lien via le POST public natif Auth, sans envoyer de bearer, sans ancien mot de passe, sans déconnecter le compte. La réponse générique ne garantit pas la livraison. Le lien reçu par la boîte confirmée ouvre la page de réinitialisation native ; la complétion remplace le marqueur par Argon2id et révoque les sessions. Le formulaire de changement d'adresse indique le préalable au lieu de demander un mot de passe inexistant. Pour les comptes historiques avec hash aléatoire indiscernable, le même bouton de récupération reste disponible sous le changement de mot de passe. BO affiche le bon libellé et résultat d'invitation ou confirmation. Les dictionnaires FR/EN et fallback restent natifs ; aucune API Auth ni route supplémentaire.

EN: the profile reads has_local_password. Without a local hash, Security offers Set my password and requests a link via the existing public Auth POST, without a bearer, current password or logout. The generic response does not guarantee delivery. The verified mailbox receives the native reset link; completion replaces the marker with Argon2id and revokes sessions. Email changes explain the prerequisite. Historical indistinguishable random hashes can use the recovery button below the ordinary password form. BO labels and reports the appropriate invitation or verification flow. Native FR/EN and fallback; no additional Auth endpoint or route.

## Extensions optionnelles du profil / Optional profile extensions

FR : un module App peut fournir `src/lib/modules/<module>/ProfileTab.ts` avec export default contenant id unique (identifiant ASCII, hors details/security/consents), title(language) traduit par le propriétaire, available() asynchrone (autorisation serveur, false en cas d'indisponibilité) et component Svelte recevant language et exposant canLeave(). Users découvre ces descripteurs après assemblage, rejette les identifiants invalides/réservés/dupliqués et n'affiche que les extensions autorisées après chargement du compte. Une URL directe vers un onglet absent revient aux informations personnelles. beforeNavigate appelle canLeave() lors d'une navigation interne hors de l'onglet ; l'extension gère son propre beforeunload. Users ne connaît ni Mails ni ses données, ne duplique pas son API et ne modifie pas les onglets Security/Consents existants. CI : hôte réel App, avec et sans Mails, refus/activation, lien direct, brouillon conservé puis abandon explicite. La CI assemble Mails depuis `dev`, comme les autres composants natifs. Composer exige explicitement Mails `dev-dev`, cohérent avec Auth et Settings, sans abaisser la stabilité globale. Remplacer les contraintes temporaires par les versions stables qualifiées avant publication.

EN: an App module may provide `src/lib/modules/<module>/ProfileTab.ts` with a default export containing unique ASCII id (not details/security/consents), owner-translated title(language), asynchronous available() (server authorization; false when unavailable), and a Svelte component receiving language and exposing canLeave(). Users discovers descriptors after assembly, rejects invalid/reserved/duplicate IDs, and shows authorized extensions only after loading the account. A direct URL to an absent tab falls back to personal information. beforeNavigate calls canLeave() for internal navigation away; the extension owns its beforeunload guard. Users has no knowledge of Mails or its data, duplicates no API and preserves existing Security/Consents tabs. CI: actual App host, with and without Mails, denial/activation, deep link, draft preservation and explicit discard. CI assembles Mails from `dev`, like the other native components. Composer explicitly requires Mails `dev-dev`, consistently with Auth and Settings, without lowering global stability. Replace temporary constraints with qualified stable versions before release.

### Synchronisation du test de navigation / Navigation test synchronization

FR : le test Playwright utilise un seul gestionnaire de dialogue et attend la fin effective de chaque confirmation (refus puis acceptation) avant de poursuivre. Le clic SvelteKit peut se terminer avant le dialogue asynchrone ; les deux anciens listeners once pouvaient donc se chevaucher. Le test vérifie explicitement les deux dialogues confirm, la conservation du brouillon après refus, la navigation après acceptation et l'absence d'écriture. Aucun changement de comportement runtime.

EN: the Playwright test uses a single dialog handler and waits for each confirmation to finish (dismiss then accept) before proceeding. A SvelteKit click can finish before the asynchronous dialog; the previous once listeners could therefore overlap. The test explicitly checks both confirm dialogs, draft preservation after dismissal, navigation after acceptance and zero writes. No runtime behavior change.


## Avatar App et extension Mails / App avatar and Mails extension (05/12/2026)

FR : les actions de suppression/relecture de la photo réutilisent les styles de formulaire de l'App, avec une présentation secondaire explicite pour la suppression. Les composants Documents portent le style du sélecteur et de l'upload. Playwright vérifie les styles calculés et conserve les tests de remplacement, aperçu et retrait. Un scénario additionnel du véritable hôte profil qualifie la réponse Mails sans modèle métier, avec expéditeur et transport disponibles et sans les sections Apparence/Modèles. Les données HTTP sont simulées dans ces scénarios navigateur ; la qualification Back assemblée de Mails est distincte. Aucun changement de droits ou de stockage.

EN: profile photo removal/reload actions reuse App form styling, with explicit secondary destructive styling for removal. Documents owns the file selector and upload styling. Playwright checks computed styles and retains replacement, preview and removal tests. An additional actual profile-host scenario qualifies a Mails response without business templates, with sender and transport available and no Appearance/Templates sections. HTTP data is mocked in these browser scenarios; Mails' assembled Back qualification is separate. No access-control or storage changes.

## Design System BO (2026-12-29)

FR : Les listes, en-têtes, formulaires modaux et la section avatar utilisent les classes natives de composition ; les contrôles de saisie utilisent les jetons de hauteur, surface, rayon et focus. Les opérations et autorisations restent inchangées. Utiliser le BO natif mis à jour avant la synchronisation du module (`symsvel update bo`, puis `symsvel update`). CI d'assemblage et CT visuels clair/sombre et responsive requis.

EN: Lists, headings, modal forms and the avatar section use native composition classes; inputs use native height, surface, radius and focus tokens. Operations and permissions are unchanged. Update the native BO before synchronizing the module (`symsvel update bo`, then `symsvel update`). Assembly CI and light/dark responsive visual crash tests are required.

## Design System BO — formulaires / forms (29/12/2026)

FR : Les formulaires d'invitation et de modification d'e-mail utilisent `bo-form`, `bo-label` et `bo-control`. Les formulaires App ne changent pas. Les styles génériques sont fournis par le BO `dev`. Aucun changement des API, de la logique métier ni des dictionnaires FR/EN.

EN: Invitation and e-mail edit forms use `bo-form`, `bo-label` and `bo-control`. App forms are unchanged. The generic styles are supplied by the BO `dev` host. APIs, business logic and FR/EN dictionaries are unchanged.

## Design System BO — hiérarchie des pages / page hierarchy (29/12/2026)

FR : Les pages BO utilisent `bo-page`, `bo-page-heading`, `bo-page-title` et `bo-page-description` du BO natif. Les contrôles et la disposition métier restent inchangés. Mettre à jour le BO `dev` avant la synchronisation du module. Aucun changement de chaînes FR/EN, d’API ou d’ACL. CT visuel clair/sombre et responsive requis.

EN: BO pages use native BO `bo-page`, `bo-page-heading`, `bo-page-title` and `bo-page-description`. Business controls and layout are unchanged. Update the BO `dev` host before synchronizing the module. No FR/EN copy, API or ACL changes. Light/dark and responsive visual crash tests are required.
