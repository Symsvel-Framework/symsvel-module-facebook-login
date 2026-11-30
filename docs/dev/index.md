# Facebook Login

## FR
Lot 1 autonome, sans route publique. Les classes OAuth construisent le dialogue Meta, échangent le code côté serveur et vérifient le token et le profil. Utiliser un client HTTP dédié sans journalisation ni profiler ; ne jamais exposer les paramètres réseau sensibles. L'appelant futur doit consommer atomiquement un state lié au navigateur avant échange. L'email n'est jamais une preuve de possession. Aucun service Auth ou Users appelé. Graph v27.0 ; ne pas mettre à jour sans vérifier le contrat Meta et les tests. Exécuter `composer install` puis `composer qa` (PHP 8.4). Voir [ADR](../adr/0001-facebook-login.md).

Traductions App : dictionnaires JSON strict exportés en TypeScript, clés app.facebook-login.<key>, intégrés par Tooling. Pas de clés fictives dans ce lot.

## EN
Isolated protocol only, with no public routes or native sessions. Use a dedicated HTTP client without profiling or logging. The future caller must atomically consume a browser-bound state before exchanging a code. Email is an unverified hint; identity is scoped to the Meta app. No Auth or Users integration yet. Run `composer install` and `composer qa` with PHP 8.4. See the ADR for remaining security and release gates.
