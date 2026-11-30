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

## Lot 2E / Identity persistence
Le stockage interne FacebookIdentityStore suit la même séparation que GoogleIdentityStore ; sa clé est le digest SHA-256 de la paire app_id / user_id avec séparation de domaine. Une identité Facebook par compte local ; aucune liaison sur email. Les mutations doivent être exécutées dans la transaction du propriétaire et sous son verrou natif. Les contraintes DB assurent l'unicité ; les collisions remontent pour rollback. Les FK Users et les contributions à l'effacement seront ajoutées au raccordement ; aucun service n'est branché à Auth. La matrice existante exécute les tests de stockage et rollback. Ne pas appeler directement depuis une route ou un callback.
The internal store uses an app-scoped digest and unique local owner, not email. Attaching and detaching require the caller's verified owner transaction and lock; a collision must roll back. The store is not yet wired to Auth/Users. Foreign keys, account lifecycle, session revocation and callback replay handling remain integration gates.

## Lot 2F / Internal Auth grant preparation
Le grant est associé à une tentative déjà consommée, avec preuve, révision de configuration, propriétaire, mode et digest d'identité. `bindGrant` et `finishLink` sont à usage unique ; `grantIdentity` ne consomme pas la référence, car Auth contrôle le rejeu des challenges et de l'émission. Tous les appels de grant et effacement exigent la transaction du propriétaire ; le verrou et la configuration native restent à raccorder. Aucun grant ni référence ne doit être envoyé au navigateur. La migration est additive et le stockage est qualifié par les tests de la matrice. Aucun service Auth n'est encore appelé.
Internal grant references follow the existing Auth contract without adding a dependency. Login and link are separate, mutations require the owner transaction, and verification checks expiry and configuration. The real owner lock, current association checks, session revocation and Auth/2FA integration remain mandatory.

## Lot 3A / Native Settings
`FacebookLoginSettings::current()` lit le vrai snapshot Settings (enabled/app_id/app_secret) et l'origine HTTPS Setup. `FacebookLoginSnapshot` lie la configuration à la révision persistée. Le verrou via current(true) requiert la transaction propriétaire ; aucun appel réseau sous verrou. L'alias CI temporaire vers la PR Settings #7 doit disparaître avant publication. Aucun nouveau mécanisme de configuration ni inscription directe par Facebook. Les CT Meta réels et les raccordements Auth/Users restent à faire.
Native Settings are disabled by default and the secret is non-public and encrypted by Settings. Restoring previous values does not revive old authorizations. Use the trusted HTTPS App origin; never supply it from an HTTP request. No login endpoint or native session is enabled in this milestone.

## Lot 3B / Native Auth and Users
Le provider facebook s'enregistre dans le registre natif Auth. Il ne reconnaît qu'une identité déjà liée et ne crée jamais de compte. Le verrou natif Users refuse les comptes inactifs, non confirmés ou anonymisés ; le snapshot Settings et l'association sont relus sous transaction. Auth seul émet la session et gère la 2FA. Les FK CASCADE et le contributeur d'effacement sont raccordés ; aucune route start/link ni interface App dans ce lot. Les tests fonctionnels SQLite utilisent les migrations Users et les services réels avec Meta simulé. La CI intermodules complète et les CT restent nécessaires. Les alias Auth/Settings sont temporaires.
The native provider resolves explicitly linked App accounts only. It does not trust a Meta email, create accounts, issue tokens or bypass 2FA. Native owner locking, settings revision and exact association revalidation precede grant binding. User deletion cascades; native erasure removes provider-owned data. Full Auth/2FA/GDPR and public-route qualification remain pending.

## Lot 3C.1 / Confirmed profile mutations
FacebookProfile utilise Auth AppCredentialConfirmation pour le mot de passe et le facteur éventuel, sous verrou propriétaire. L'échange Meta précède la transaction ; la configuration et l'identité sont revérifiées avant association. La dissociation reste possible lorsque le fournisseur est désactivé et révoque les sessions natives du compte. Aucun endpoint à ce stade. Le test utilise le facteur simulé ; qualification réelle TwoFactor et interface FR/EN restent à faire. Le BO Settings affiche encore les libellés bruts des définitions : correction commune requise, pas de contournement spécifique.
The internal profile service reuses native credential confirmation, including the local factor when enabled. It never issues a session; unlink erases provider data and revokes the owner's native sessions atomically, even when Facebook is disabled. No public profile route yet. Real TwoFactor qualification and native FR/EN settings labels are release gates.

### Qualification du quota / Sensitive-action quota
FR : la confirmation native réserve ses quotas avant la vérification des identifiants, y compris lors d'un échec. Une nouvelle tentative valide dans la même tranche reste refusée. Le test de dissociation avance l'horloge injectée de 31 secondes pour franchir les deux fenêtres fixes (compte 30 s, IP 10 s), sans modifier la politique Auth ni réinitialiser le quota.
EN: native credential confirmation reserves its fixed-window quotas even when credential verification fails. The unlink test checks rejection within the same window and success after advancing the injected clock by 31 seconds. No runtime quota relaxation or reset is used.

## Lot 3C.2 / HTTP contract
Toutes les routes sont POST, origine App exacte, JSON borné pour les mutations et Bearer natif pour le profil. Les réponses ne posent aucun cookie et ne sont pas mises en cache. Les erreurs sont des codes machine à traduire dans l'App (FR/EN) : invalid_request (400), unauthorized (401), forbidden (403), unavailable (409 ou 429). Aucune chaîne utilisateur PHP. La connexion finale utilise le contrôleur Auth existant.
All endpoints use POST and the trusted App origin, with native App bearer authentication for profile operations. No provider endpoint issues a session or cookie. The native Auth endpoint handles login completion and second-factor challenges. Error codes are locale-neutral; FR/EN App dictionaries remain mandatory.

| Endpoint | Request fields | Success |
|---|---|---|
| /apiopen/facebook-login/status | none | enabled |
| /apiopen/facebook-login/start | browser_proof | authorization_url |
| /api/facebook-login/profile/status | none | enabled, linked |
| /api/facebook-login/profile/start | browser_proof | authorization_url |
| /api/facebook-login/profile/complete | code, state, browser_proof, password, factor_code (nullable) | status: linked |
| /api/facebook-login/profile/unlink | password, factor_code (nullable) | status: unlinked, session_revoked: true |
| /apiopen/auth/browser/external/facebook (Auth) | code, state, browser_proof | native Auth response |

FR : la recette reste non publiée ; le test de cohérence des six routes ne remplace pas le test d'import réel Tooling ni le kernel assemblé. Maintenir le module désactivé jusqu'à qualification.
EN: the Flex recipe remains unpublished. Attribute checks do not replace assembled routing/container qualification.

## Lot 3D.1 / Native App entry
FR : LoginAction et le callback Svelte utilisent les services App natifs. La preuve d'onglet est consommée une seule fois, l'URL est nettoyée avant l'appel Auth, et l'association exige la session et les identifiants locaux. Les textes sont dans les dictionnaires natifs FR/EN (clés app.facebook-login.*), avec fallback EN et tests de cohérence. La CI assemble l'App épinglée dans un workspace jetable ; elle ajoute uniquement dans cette copie le callback Facebook aux routes publiques et à l'exclusion du Tracking. Le raccordement hôte définitif et les tests navigateur restent nécessaires avant tout déploiement.
EN: native login extension, browser-bound callback and FR/EN dictionaries with EN fallback. The CI uses a pinned disposable App fixture; the actual host must register Facebook as a public external-auth callback and suppress privacy/tracking runtimes there. Browser qualification, profile panel, branding and real Meta CT remain pending.

## Lot 3D.2 / Profile security extension
FR : ProfileSecurity.svelte est découvert par le glob natif du profil Users. Le panneau affiche le statut, autorise l'association si activée et non liée, et permet la dissociation même si désactivée. Le mot de passe et le facteur ne sont jamais persistés. La réponse de dissociation doit confirmer la révocation des sessions, puis logoutApp nettoie la session locale et le cookie via Auth. Les libellés FR/EN existants sont réutilisés. La CI assemble Users (commit 1e680f63152db63ebe29b1de01b76b4f2eeb9e45) dans la copie App et exécute Vitest et Playwright avec API et Meta simulés. Les CT réels, la 2FA backend assemblée, l'absence de tracking sur callback avec consentement et la coexistence Google/Facebook restent à qualifier.
EN: the native Users profile security outlet discovers the module automatically. Linking depends on availability; unlinking remains possible when disabled. Credentials stay transient, and explicit session revocation is required before native logout. Native bilingual dictionaries are reused. The assembled browser tests exercise login, callback replay, link confirmation, cancel and unlink. These are mocked browser scenarios, not real Meta tests.

## Lot 3E.1 / Tracking isolation
FR : la CI assemble les vrais modules GDPR et Tracking sur l'App de qualification. Le scénario navigateur charge GA4 et Meta Pixel simulés après consentement, puis navigue vers le callback Facebook. Les assertions portent sur un nouveau document sans SDK, sans appel de consentement ni projection supplémentaires, sans nouvelle requête tierce et sans Referer ; la preuve d'onglet est consommée et le consentement existant est conservé. Aucun accès aux services Meta réels. Le classificateur hôte Facebook est encore ajouté exclusivement dans la copie CI ; le raccordement de production et les notifications de suppression restent à réaliser.
EN: the assembled browser test uses the actual GDPR and Tracking modules with mocked APIs and intercepted SDKs. After accepting GA4 and Meta Pixel, navigation to the OAuth callback must use a fresh document with no tracking globals, additional consent/projection calls or third-party requests. The callback URL is cleared, the exchange has no referrer, the attempt cannot be replayed and existing consent is preserved. Production host integration and real Meta callback qualification remain release gates.
