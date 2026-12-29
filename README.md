# Users

<!-- symsvel-brand:start -->
<p align="center">
  <a href="https://symsvel.com/"><img src="https://raw.githubusercontent.com/Symsvel-Framework/symsvel-tooling/07264829c404bcaecf1d8ce25c6a71e5beab2ae9/resources/documentation/theme/mark.png" alt="SymSvel Framework" width="48"></a>
  &nbsp;&nbsp;
  <a href="https://doc.symsvel.com/"><img src="https://raw.githubusercontent.com/Symsvel-Framework/symsvel-tooling/07264829c404bcaecf1d8ce25c6a71e5beab2ae9/resources/documentation/theme/zeko.webp" alt="Zeko, le gecko SymSvel" width="88"></a>
</p>
<p align="center"><a href="https://symsvel.com/">Site officiel</a> · <a href="https://doc.symsvel.com/">Documentation développeur</a></p>
<!-- symsvel-brand:end -->

> [!IMPORTANT]
> **Vous souhaitez utiliser SymSvel ? Rendez-vous sur [SymSvel CLI](https://github.com/Symsvel-Framework/symsvel-cli).** Ce dépôt est un **composant du framework**, pas un point d'installation autonome. Création de projets, installation des modules et mises à jour passent par la CLI. Les éventuelles commandes Composer, npm ou Symfony décrites ci-dessous concernent le travail des mainteneurs, sauf indication explicite contraire.

> [!WARNING]
> **SymSvel est en cours de développement.** Les fonctionnalités et procédures peuvent évoluer ou présenter des anomalies. **Utilisation à vos risques et périls.**

Module SymSvel (manifest schema 1).

## Intégration continue GitHub-hosted (22/11/2026)

Le workflow public `.github/workflows/qa.yml` utilise désormais **GitHub-hosted Ubuntu 24.04** au lieu des runners Docker du mainteneur. Les tests PHP 8.4 ainsi que les intégrations BO et App SvelteKit/Node.js 24 restent actifs. Les tests d'interface installent Chromium et ses dépendances système lorsque nécessaire.

Les runners auto-hébergés sont réservés à `symsvel-packages` et `symsvel-recipes`, qui restent privés. Une CI verte ne dispense pas des crash-tests locaux.


## Migration Schema portable

La migration initiale est `Migration/Version20200101000230.php`, version immuable. Elle décrit la table `symsvel_users` via Doctrine DBAL `Schema` (sans SQL PostgreSQL spécifique) et conserve les colonnes, contraintes et index de la migration précédente. Le Tooling convertit ces opérations en SQL de la plateforme configurée après le setup. Validation requise : CI, puis crash-tests PostgreSQL et MySQL sur XT. Cette branche dépend du compilateur Tooling déjà mergé.

## Licence MIT et contributions

Ce dépôt est distribué sous [licence MIT](LICENSE). Le code peut être utilisé, modifié et redistribué, y compris dans des projets commerciaux ou propriétaires, dans les conditions de cette licence (notamment la conservation de la notice de copyright et de licence).

**Contribuer :** créer un fork, puis proposer une pull request vers `dev` lorsque cette branche existe, sinon vers la branche par défaut. Expliquer la modification et fournir les tests et la documentation concernés. Les mainteneurs conservent la maîtrise des revues, des validations (CI et crash-tests), de l'intégration et des releases officielles. Une PR ne garantit pas son acceptation.

**Versions officielles :** seules les versions diffusées par l'organisation [Symsvel-Framework](https://github.com/Symsvel-Framework) sont officielles. Les forks sont libres sous MIT, mais ne doivent pas être présentés comme officiellement approuvés par les mainteneurs. Cette distinction n'ajoute aucune restriction aux droits accordés par la licence MIT sur le code.

## Participer et soutenir le projet

SymSvel est un projet en cours de développement. Pour contribuer, proposer une amélioration ou échanger avec le mainteneur : **[xavier@xavier-tezza.fr](mailto:xavier@xavier-tezza.fr)**.

SymSvel vous est utile et vous souhaitez me remercier ? **Offrez-moi une bière ! 🍺** (lien PayPal à compléter avant l'ouverture publique).

## Promotion stable (24/11/2026)

Auth `^1.1` est obligatoire pour `NewPasswordPolicy`. Les autres dépendances natives restent en `^1.0`. Le canal `dev` garde ses contraintes de développement. La CI stable doit utiliser une vraie release Auth, jamais un alias dev. Publication après indexation des dépendances et CI vertes.

## Maintenance Composer / Composer maintenance (2026-12-18)

FR : le catalogue Satis public `https://packages.symsvel.com` est déclaré explicitement dans `.github/dependabot.yml` pour les seuls jobs Composer. Le proxy Dependabot a bloqué cet hôte (`egress not allowlisted`, HTTP 403) malgré son accès public. Le registre ne requiert ni secret ni authentification ; Packagist, les contraintes Composer, la sélection des mises à jour et les règles de maintenance existantes restent inchangés. La configuration doit être présente sur la branche par défaut `main` pour être active ; les mises à jour restent ciblées sur `dev`. Vérifier le prochain job Composer Dependabot avant de conclure à la résolution de l'incident.

EN: the public Satis catalogue `https://packages.symsvel.com` is explicitly declared in `.github/dependabot.yml` for Composer jobs only. The Dependabot proxy blocked this host (`egress not allowlisted`, HTTP 403) despite its public availability. The registry requires no secret or authentication; Packagist, Composer constraints, update selection and existing maintenance rules remain unchanged. The configuration must be present on the default `main` branch to be active; version updates still target `dev`. Verify the next Dependabot Composer job before declaring the incident resolved.

## Promotion stable décembre 2026 / December 2026 stable promotion

FR : les contraintes Composer stables minimales de cette promotion sont : `module-auth: ^1.2`, `module-mails: ^1.1`, `module-settings: ^1.0.3`, `module-documents: ^1.0`, `module-gdpr: ^1.0`. Aucun contournement de stabilité : la CI doit résoudre les tags réels avant merge. Le canal dev est inchangé ; les guides de la PR #8 restent inclus.

EN: the minimum stable Composer constraints for this promotion are listed above. CI must resolve actual tags before merge; no stability bypass. The development channel is unchanged; the guides from PR #8 are retained.

## Qualification des avatars / Avatar qualification (2026-12-29)

FR : les tests d’intégration SQLite des avatars appliquent aussi la migration Documents `Version20261215070000` (générations, emplacements et projections publiques), issue du paquet installé. Le schéma de test reflète ainsi le cycle de vie des documents sans dupliquer leurs tables dans Users. Aucun changement de migration en production.

EN: the SQLite avatar integration tests also apply the installed Documents package migration `Version20261215070000` (generations, slots and public projections). The test schema therefore reflects the document lifecycle without duplicating Documents tables in Users. No production migration is changed.
