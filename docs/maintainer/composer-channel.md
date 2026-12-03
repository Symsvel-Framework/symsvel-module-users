# Compatibilité Composer

La branche Git `dev` (`dev-dev` pour Composer) déclare l'alias `1.1.x-dev`, correspondant à la série publiée 1.1, afin de satisfaire les contraintes SemVer des modules consommateurs. Les projets du canal dev exigent explicitement `dev-dev` ; les contraintes de release restent inchangées. Ne pas supprimer cet alias lors d'une promotion sur main. Vérifier la résolution conjointe de tous les modules natifs avant publication (CI Back et CT XT).

Le dépôt Composer de distribution stable déclaré par le manifeste est `https://packages.symsvel.com`. Les sources VCS et les alias de développement restent inchangés.


## Documents (03/12/2026)

FR : Users déclare Documents explicitement dans Composer et son manifeste, avec la contrainte `dev-dev` et le dépôt VCS prioritaire pour le canal de développement. La CI PHP vérifie fileinfo et résout la vraie dépendance ; les hôtes BO et App assemblent également les composants Documents et leurs dictionnaires natifs. Lors de la promotion, remplacer la contrainte de développement par une release Documents qualifiée et vérifier les installations avec et sans App ainsi que les mises à jour existantes. Aucune release n'est effectuée par cette passe.

EN: Users explicitly declares Documents in Composer and its manifest, using `dev-dev` and a prioritized VCS repository on the development channel. PHP CI resolves the real dependency and enables fileinfo; the BO and App hosts also assemble Documents components and native dictionaries. At promotion, use a qualified Documents release and check installations with and without App and upgrades of existing projects. This step does not publish a release.


FR : la QA avatar construit le résolveur Documents avec le paramètre nommé backendOrigin, conformément au contrat natif (le second paramètre positionnel est un StoragePathResolver). Les erreurs de montage PHP ne doivent pas être confondues avec un défaut de stockage. Le lint des composants Documents est corrigé dans leur dépôt propriétaire, sans exemption dans Users.

EN: avatar QA constructs the Documents resolver using the named backendOrigin parameter, matching the native contract (the second positional parameter is a StoragePathResolver). PHP fixture setup errors must not be mistaken for storage failures. Documents component lint is fixed in the owning repository, without exemptions in Users.
