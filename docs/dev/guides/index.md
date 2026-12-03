# Users

Module natif installé uniquement lorsque le projet possède une App. Il gère les comptes des utilisateurs, séparément des administrateurs BO.

## Utiliser le module

Un utilisateur peut s'inscrire depuis l'App. Il reçoit un message de confirmation et ne peut ouvrir sa session avant la vérification de son adresse. Depuis le BO, un administrateur autorisé peut inviter un utilisateur, renvoyer l'invitation, modifier son profil ou désactiver son compte.

## Configuration

Configurez l'origine App au Setup et le transport Mails. La langue du compte est choisie parmi les langues disponibles. La politique 2FA de l'App relève de TwoFactor.

## API

| Route | Fonction |
| --- | --- |
| POST /apiopen/users/register | Inscription |
| GET /apibo/users | Liste BO |
| POST /apibo/users | Invitation BO |
| PATCH /apibo/users/{id} | Modifier un compte |
| POST /apibo/users/{id}/invitations/resend | Renvoyer une invitation |
| DELETE /apibo/users/{id} | Supprimer selon les contrôles serveur |

L'inscription retourne une réponse générique pour les entrées valides afin de ne pas révéler si une adresse existe. Si le mail n'est pas reçu, utilisez le parcours de renvoi plutôt que de créer un second compte. Les autorisations BO sont contrôlées sur le serveur. Les entités métier peuvent référencer le compte utilisateur ; ne modifiez pas ses champs d'authentification directement.


## Profil personnel

Le profil App conserve le shell de son interface. Les informations de compte et le changement d’adresse sont regroupés dans un bloc ; le changement de mot de passe possède un second bloc indépendant. Les deux blocs sont côte à côte si la largeur le permet, puis empilés sur écran étroit. Le choix de langue utilise `/apiopen/languages`, qui respecte `languages.multilingual`, et ne s’affiche que lorsque plusieurs langues sont disponibles. Les parcours de confirmation et de sécurité restent inchangés.


### Scopes natifs

Back, BO et App. Le BO conserve `/users` ; App fournit `/register`, `/activate`, `/profile` et `/verify-email-change`. Les anciennes routes de test App/Front ne sont plus distribuées.

## Invitation, confirmation, mot de passe / Invitation, confirmation, password

FR : depuis la liste BO, renvoyer le lien adapté au compte en attente : invitation pour choisir un mot de passe, confirmation d'adresse pour une inscription App. La route de renvoi historique reste compatible ; le statut indique invitation_resent, verification_resent ou mail_unavailable. Un compte inscrit via Google pourra définir son premier mot de passe par récupération native après preuve de sa boîte. L'API du profil ne divulgue qu'un booléen has_local_password, jamais le hash. Les anciennes invitations sans marqueur nécessitent confirmation de boîte puis récupération ; aucun hash historique n'est changé automatiquement.

EN: resend the appropriate link from BO: password-choosing invitation for invited accounts, mailbox verification for App signups. The existing resend route returns invitation_resent, verification_resent or mail_unavailable. Google registrations can set a first local password through native verified-mailbox recovery. The profile returns only has_local_password, never the hash. Legacy pending invitations without a marker require mailbox verification then recovery; historical hashes are not changed automatically.

FR : Profil > Sécurité affiche « Définir mon mot de passe » pour une nouvelle inscription externe. Demandez le lien, ouvrez le mail et choisissez votre mot de passe sans ancien mot de passe. La demande ne vous déconnecte pas ; la validation révoque vos sessions. Reconnectez-vous, puis associez ou dissociez les fournisseurs en utilisant votre mot de passe App. Un bouton de récupération reste disponible également pour les comptes ayant un hash local.

EN: Profile > Security offers Set my password for a new external signup. Request the link, open the email and choose your password without an old password. The request keeps you signed in; completion revokes sessions. Sign in again, then link/unlink using your App password. Recovery is also available for accounts that already have a local hash.

## Extensions optionnelles du profil / Optional profile extensions

FR : un module App peut fournir `src/lib/modules/<module>/ProfileTab.ts` avec export default contenant id unique (identifiant ASCII, hors details/security/consents), title(language) traduit par le propriétaire, available() asynchrone (autorisation serveur, false en cas d'indisponibilité) et component Svelte recevant language et exposant canLeave(). Users découvre ces descripteurs après assemblage, rejette les identifiants invalides/réservés/dupliqués et n'affiche que les extensions autorisées après chargement du compte. Une URL directe vers un onglet absent revient aux informations personnelles. beforeNavigate appelle canLeave() lors d'une navigation interne hors de l'onglet ; l'extension gère son propre beforeunload. Users ne connaît ni Mails ni ses données, ne duplique pas son API et ne modifie pas les onglets Security/Consents existants. CI : hôte réel App, avec et sans Mails, refus/activation, lien direct, brouillon conservé puis abandon explicite. La CI assemble Mails depuis `dev`, comme les autres composants natifs. Composer exige explicitement Mails `dev-dev`, cohérent avec Auth et Settings, sans abaisser la stabilité globale. Remplacer les contraintes temporaires par les versions stables qualifiées avant publication.

EN: an App module may provide `src/lib/modules/<module>/ProfileTab.ts` with a default export containing unique ASCII id (not details/security/consents), owner-translated title(language), asynchronous available() (server authorization; false when unavailable), and a Svelte component receiving language and exposing canLeave(). Users discovers descriptors after assembly, rejects invalid/reserved/duplicate IDs, and shows authorized extensions only after loading the account. A direct URL to an absent tab falls back to personal information. beforeNavigate calls canLeave() for internal navigation away; the extension owns its beforeunload guard. Users has no knowledge of Mails or its data, duplicates no API and preserves existing Security/Consents tabs. CI: actual App host, with and without Mails, denial/activation, deep link, draft preservation and explicit discard. CI assembles Mails from `dev`, like the other native components. Composer explicitly requires Mails `dev-dev`, consistently with Auth and Settings, without lowering global stability. Replace temporary constraints with qualified stable versions before release.

### Synchronisation du test de navigation / Navigation test synchronization

FR : le test Playwright utilise un seul gestionnaire de dialogue et attend la fin effective de chaque confirmation (refus puis acceptation) avant de poursuivre. Le clic SvelteKit peut se terminer avant le dialogue asynchrone ; les deux anciens listeners once pouvaient donc se chevaucher. Le test vérifie explicitement les deux dialogues confirm, la conservation du brouillon après refus, la navigation après acceptation et l'absence d'écriture. Aucun changement de comportement runtime.

EN: the Playwright test uses a single dialog handler and waits for each confirmation to finish (dismiss then accept) before proceeding. A SvelteKit click can finish before the asynchronous dialog; the previous once listeners could therefore overlap. The test explicitly checks both confirm dialogs, draft preservation after dismissal, navigation after acceptance and zero writes. No runtime behavior change.


## Avatar utilisateur / User avatar (development)

FR : Users consomme le module natif Documents. La première étape qualifie la politique métier côté serveur : JPEG, PNG et WebP détectés par contenu, 2 Mio au maximum, stockage privé uniquement. Le chemin relatif `users/{user}/avatars/{operation}` utilise exclusivement l'identifiant du compte autorisé et un identifiant d'opération aléatoire créé côté serveur. Le service interne UserAvatarStorage ne constitue pas un contrôle d'accès. Aucun identifiant de document fourni par le navigateur ne doit autoriser une lecture ou une mutation. Les tests emploient les migrations et le stockage réel Documents. Cette étape n'expose aucun écran ou endpoint : relation durable, compensation, RGPD, autorisations, UI et CT restent à qualifier avant livraison.

EN: Users consumes the native Documents module. The first step qualifies the server-side business policy: content-detected JPEG, PNG and WebP, up to 2 MiB, private storage only. The relative path `users/{user}/avatars/{operation}` uses only the authorized account ID and a server-generated random operation ID. The internal UserAvatarStorage service is not an access-control boundary. A browser-supplied document ID must never authorize reads or mutations. Tests use actual Documents migrations and storage. This step exposes no screens or endpoints: durable attachment, compensation, GDPR, authorization, UI and installation crash tests remain release gates.


### Rattachement et intentions durables / Durable attachment and intents

FR : migration additive `Version20261203160000` : Users possède deux tables DBAL natives, `symsvel_user_avatars` (un document privé par compte, clés étrangères RESTRICT vers Users et Documents) et `symsvel_user_avatar_operations` (intentions de création et de nettoyage conservées même après retrait d'un compte). Aucun changement des migrations historiques. Ces tables techniques sont gérées par migrations Schema explicites comme les tables Documents, pas par l'ORM des modules métier locaux. UserAvatarRelations verrouille le compte (SQLite : écriture de verrouillage ; autres SGBD : FOR UPDATE), réserve une intention avant l'upload indépendant de Documents, puis rattache dans une transaction séparée. Le dossier d'opération et les métadonnées persistées doivent correspondre exactement à l'intention. Un remplacement détache et enregistre le nettoyage de l'ancien document dans la même transaction. Une suppression de compte pourra joindre cette transaction pour détacher sans perdre l'intention. La suppression physique se fait après commit, avec reprise explicite si Documents conserve une intention de suppression. Les créations ambiguës restent journalisées, jamais annulées silencieusement. Les tests SQLite rejouent les migrations sur des comptes préexistants, vérifient le verrou de rattachement, l'isolation, le rollback, les clés étrangères et les intentions après erreur. L'orchestration HTTP, l'intégration RGPD, la réconciliation des créations interrompues, la qualification multi-SGBD et les interfaces restent à réaliser avant toute mise à disposition.

EN: additive migration `Version20261203160000`: Users owns two native DBAL tables, `symsvel_user_avatars` (one private document per account, RESTRICT foreign keys to Users and Documents) and `symsvel_user_avatar_operations` (creation and cleanup intents retained even after account removal). No historical migration changes. These technical tables use explicit Schema migrations, like Documents tables, rather than local business module ORM generation. UserAvatarRelations locks the account (SQLite write lock; other engines FOR UPDATE), persists an intent before the independent Documents upload, then attaches in a separate transaction. The operation directory and persisted metadata must exactly match the intent. Replacement detaches and records cleanup of the previous document in the same transaction. Account removal can join its transaction without losing the intent. Physical deletion runs after commit, with explicit recovery if Documents retains a deletion intent. Ambiguous creations remain journaled and are never silently discarded. SQLite tests apply migrations to existing accounts and verify attachment locking, isolation, rollback, foreign keys and intents after failure. HTTP orchestration, GDPR integration, interrupted creation reconciliation, multi-engine qualification and interfaces remain delivery gates.


### API Avatar / Avatar API

FR : `GET|POST|DELETE /api/users/profile/avatar` et `GET /api/users/profile/avatar/preview` résolvent exclusivement le sujet App du Bearer natif. Aucun identifiant de compte ou document fourni par le navigateur n'est accepté. Côté BO, `GET|POST|DELETE /apibo/users/{id}/avatar` et `GET /apibo/users/{id}/avatar/preview` utilisent les ACL Users existantes : list pour la lecture, update pour les mutations. Les comptes neutralisés ne sont pas accessibles. POST accepte uniquement multipart/form-data avec le champ file. GET retourne data null ou les métadonnées DocumentItem (id, originalName, mimeType, size, visibility), jamais de clé physique. Preview utilise DocumentResponseFactory, et les réponses sont no-store. DELETE est idempotent et retourne data null. Une demande de remplacement est réautorisée après l'upload ; un refus définitif entraîne une compensation durable du document non attaché, sans supprimer l'ancien. Un résultat ambigu préserve les intentions. Les erreurs Documents sont traduites via le service natif FR/EN, fallback EN ; les autres erreurs utilisent des codes HTTP/JSON stables destinés à l'i18n de l'interface. Les tests qualifient les contrôleurs avec Bearers natifs réels, BDD et stockage réels, et décision ACL BO simulée. La qualification HTTP complète, la suppression de compte/RGPD, la reprise des interruptions et les interfaces restent requises avant CT.

EN: `GET|POST|DELETE /api/users/profile/avatar` and `GET /api/users/profile/avatar/preview` resolve only the native App Bearer subject. Browser-supplied account and document IDs are never accepted. BO `GET|POST|DELETE /apibo/users/{id}/avatar` and `GET /apibo/users/{id}/avatar/preview` use the existing Users ACLs: list for reading, update for mutations. De-identified accounts are unavailable. POST accepts only multipart/form-data with the file field. GET returns data null or DocumentItem metadata (id, originalName, mimeType, size, visibility), never a storage key. Preview uses DocumentResponseFactory, and responses are no-store. DELETE is idempotent and returns data null. A replacement request is reauthorized after upload; definite rejection durably compensates the unattached document without removing the previous one. Ambiguous results retain intents. Documents errors use the native FR/EN translator with EN fallback; other errors use stable HTTP/JSON codes for interface i18n. Controller tests use real native Bearers, database and storage, and a simulated BO ACL decision. Full HTTP qualification, account deletion/GDPR, interruption recovery and interfaces remain required before CT.
