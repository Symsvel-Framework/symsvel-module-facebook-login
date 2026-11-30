# Facebook Login

## FR
Lot 1 autonome, sans route publique. Les classes OAuth construisent le dialogue Meta, échangent le code côté serveur et vérifient le token et le profil. Utiliser un client HTTP dédié sans journalisation ni profiler ; ne jamais exposer les paramètres réseau sensibles. L'appelant futur doit consommer atomiquement un state lié au navigateur avant échange. L'email n'est jamais une preuve de possession. Aucun service Auth ou Users appelé. Graph v27.0 ; ne pas mettre à jour sans vérifier le contrat Meta et les tests. Exécuter `composer install` puis `composer qa` (PHP 8.4). Voir [ADR](../adr/0001-facebook-login.md).

Traductions App : dictionnaires JSON strict exportés en TypeScript, clés app.facebook-login.<key>, intégrés par Tooling. Pas de clés fictives dans ce lot.

## EN
Isolated protocol only, with no public routes or native sessions. Use a dedicated HTTP client without profiling or logging. The future caller must atomically consume a browser-bound state before exchanging a code. Email is an unverified hint; identity is scoped to the Meta app. No Auth or Users integration yet. Run `composer install` and `composer qa` with PHP 8.4. See the ADR for remaining security and release gates.

## Lot 2A / Temporary authorizations
`FacebookAttemptStore` persiste les digests du state et de la preuve, le contexte login/link et le quota, jamais le code OAuth ni le token. `FacebookAuthorizationFlow` lie les tentatives à la révision persistée de configuration et consomme atomiquement avant l'échange ; durée 5 minutes, une tentative par IP et tranche de 10 secondes. La CI utilise SQLite. Aucun endpoint ni intégration Settings/Users. L'identifiant local en mode link est uniquement un contexte de liaison, pas une preuve d'authentification ; le futur appelant doit prouver la session et relire les réglages actifs. Ne pas appeler le client de bas niveau directement depuis un contrôleur.

The internal flow stores only digests and context; a single autocommitted conditional UPDATE consumes state before any remote request. The caller must supply a trusted persisted configuration revision and verified link owner. No route, identity association or native session is exposed. SQLite tests exercise the migration and replay protection; cross-database qualification remains pending.

## Lot 2B / HTTP transport
Le service privé FacebookOAuthClient est construit par sa factory, hors client Framework partagé et profiler. Ne pas remplacer cette factory par un autowiring HTTP global. TLS vérifié, pas de proxy ni de redirection, réponses de 64 Kio maximum et erreurs sans contenu sensible. HttpClient >= 8.1.12 dans la série 8.x. Les systèmes d'observabilité externes restent à configurer pour exclure les requêtes et leurs paramètres. Aucun endpoint public.
The private OAuth client uses a standalone factory without framework logging, retries or profiling. Direct verified HTTPS, no redirects, bounded responses and fail-closed parsing. External APM and network logging must still be configured not to capture credentials. Real Meta protocol qualification remains pending.

## Lot 2C / Database qualification
La CI exécute les tests de migration et de concurrence sur SQLite, PostgreSQL 17, MySQL 8.4 et MariaDB 11.4. Pour un test local serveur, définir `SYMSVEL_FACEBOOK_TEST_DATABASE_URL` sur une base vide jetable, puis lancer `vendor/bin/phpunit -c back/phpunit.xml.dist back/tests/Integration`. Ne jamais utiliser une base applicative ; les tests créent et retirent leur table. Le test concurrent nécessite pcntl (Linux/macOS), deux connexions distinctes et aucune connexion PDO héritée du fork. La CI exige pcntl sur la matrice serveur. 
The database suite uses the actual migration and rollback, independent connections and a synchronized race for quota reservation and state consumption. Use only a disposable empty test database. With no URL, SQLite is used (a temporary file for concurrency). Windows without pcntl skips the process contention test; hosted Linux CI covers it.

## Lot 2D / Signed callbacks
`FacebookSignedRequest::verify` authentifie une enveloppe signée Meta et retourne uniquement le sujet app-scoped, la date et une empreinte. La fenêtre de fraîcheur doit être explicitement choisie et qualifiée contre les retries Meta ; aucune protection persistante contre le rejeu n'est encore fournie. Le type d'événement n'est pas signé séparément : ne jamais transformer ce résultat seul en ordre de suppression. Le futur adaptateur doit vérifier le contexte, la réassociation, les secrets et les transactions GDPR/Users. Aucune route, aucun effacement et aucun statut fictif.
The verifier authenticates the canonical signed envelope, not the callback purpose. It rejects malformed, oversized, wrong-key, wrong-algorithm and out-of-window requests. The future caller must qualify delivery freshness, event substitution and idempotency before exposing endpoints. No account or data is erased by the verifier.
