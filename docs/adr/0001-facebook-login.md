# ADR 0001 : Facebook Login optionnel pour App

Statut : lots 1 et 2 en qualification, non publiable. Référence : ADR 0001 GoogleLogin sur feat/initial-architecture ; le fournisseur Meta réutilisera le contrat Auth, sans dépendance GoogleLogin.

## Protocole
OAuth 2.0 Authorization Code web, sans SDK navigateur ni OIDC inventé. API Graph v27.0 épinglée au lot 1. Le secret reste serveur. State aléatoire 256 bits ; stockage atomique, preuve navigateur, durée courte et empreinte de configuration à réaliser avant tout endpoint. PKCE non implémenté : le guide Meta consulté ne documente pas son support pour ce flux ; à confirmer avant exposition. Le retour App HTTPS dérive exclusivement de Setup et doit correspondre à la liste Meta. Échange serveur, inspection /debug_token (validité, application, type USER, expirations, scopes, sujet), puis /me avec appsecret_proof et comparaison du sujet. Aucun token conservé. Transport dédié non profilé et non journalisé, aucune redirection HTTP, erreurs fermées. Les GET Meta portent des secrets dans la query : exclure les URL du profiler, traces, logs et messages d'erreur avant intégration. Pas de route publique ; le transport privé est explicitement enregistré au lot 2B.

## Identité
Identifiant scoped à l'application Meta : paire app_id/user_id. Email facultatif et non autoritatif ; aucune association automatique sur email, aucune confirmation de boîte par Meta. Le parcours d'inscription, si activé, devra utiliser le mécanisme natif de confirmation locale avant association. Auth reste propriétaire de la session, des cookies et de la 2FA ; Users des comptes et de la confirmation. Interdit BO et Front. Settings fournit à terme activation désactivée par défaut, secret chiffré et révision persistante. Prévoir suppression/anonymisation, révocation Meta, callback de désautorisation et suppression de données, protection du dernier moyen de connexion et désinstallation. Pas de publication Satis/Flex avant qualification complète.

## Sources
- https://developers.facebook.com/documentation/facebook-login/guides/advanced/manual-flow
- https://developers.facebook.com/docs/graph-api/reference/debug_token/
- https://developers.facebook.com/docs/graph-api/guides/secure-requests/
- https://developers.facebook.com/docs/graph-api/

## Lots
1. Noyau protocole et tests simulés. 2. État temporaire et sécurité locale, sans dépendance intermodule tant que les contrats ne sont pas stabilisés. 3. Settings/Auth/Users, App, GDPR/Tracking et callbacks Meta. 4. CI assemblée, CT Meta réel, documentation et publication après validation.

## Lot 2A : autorisations temporaires autonomes
Migration DBAL dédiée, sans FK Users à ce stade (raccordement et effacement à qualifier). State et preuve navigateur sous HMAC séparés, aucun secret OAuth ni code ni token stocké. Expiration 300 s ; réservation unique par IP normalisée (IPv4-mapped IPv6 compris) et tranche de dix secondes, conservée après consommation. Nettoyage opportuniste par lots bornés. Consommation par UPDATE conditionnel unique en autocommit avec comparaison du mode, propriétaire, empreinte de configuration et preuve ; aucun SELECT préalable ni transaction maintenue sur le réseau. La révision persistée de Settings est injectée explicitement dans l'empreinte, sans dépendance au module. Le futur adaptateur doit relire la configuration active, contrôler origine et session App et ne jamais accepter de révision ou propriétaire fournis par le navigateur. Le flow interne consomme avant échange, même si code invalide ou erreur distante. Pas de route ni de session Auth. Tests SQLite ; contention multi-SGBD et contrats Settings/Users restent à qualifier. La v27.0 est indiquée comme actuelle par https://developers.facebook.com/docs/graph-api/guides/versioning/.

## Lot 2B : transport HTTP isolé
Le bundle enregistre explicitement le client OAuth privé via sa factory standalone, sans autowiring du client HTTP Framework, profiler, logger ou retry automatique. TLS vérifié, redirections interdites et proxy contourné (no_proxy=*). Le serveur doit autoriser une sortie HTTPS directe vers graph.facebook.com ; la configuration d'infrastructure ne doit pas tracer les URL ou en-têtes sensibles. Réponses limitées à 64 Kio (progression et taille finale), JSON borné en profondeur, erreurs fermées sans propagation de détails Meta. Dépendance symfony/http-client ^8.1.12 (correctif du 25 novembre 2026 : CVE-2026-134792, https://symfony.com/blog/cve-2026-134792-httpclient-lets-the-proxy-header-of-a-request-choose-the-proxy-of-outgoing-requests-in-cli-sapi-http-workers). Voir https://symfony.com/doc/current/http_client.html pour le comportement standalone et la journalisation.
Le guide officiel Meta de flux web manuel ne liste toujours pas PKCE ; ne pas déduire sa prise en charge ou son absence. La vérification réelle du flux et le traitement de cette exigence restent des barrières avant activation. Le client n'est pas un contrôleur et aucun secret n'est persisté.
