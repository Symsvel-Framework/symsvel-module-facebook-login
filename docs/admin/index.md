# Facebook Login

## FR
Module non opérationnel dans ce lot. Pour les futurs CT, créer une application Meta Developers distincte, configurer Facebook Login web, ajouter le compte de test au rôle autorisé et enregistrer exactement le callback HTTPS de l'App : /facebook-login/callback. Ne jamais transmettre l'App Secret dans une conversation, un commit ou une URL publique. Les paramètres BO ne sont pas encore disponibles. Vérifier les exigences de revue Meta avant publication.

## EN
Not operational in this milestone. For future crash tests, create a separate Meta developer app, configure web login, authorize the tester and register the exact HTTPS App callback. Never share the App Secret. Admin settings and production approval are pending.

Lot 2A : les tentatives expirent après cinq minutes. Aucun réglage ni bouton n'est encore disponible.

Milestone 2A: attempts expire after five minutes; no administrator settings or login button are available yet.

Lot 2D : le vérificateur des notifications Meta est disponible en interne. Ne pas renseigner d'URL de désautorisation ou suppression dans le tableau de bord avant l'intégration et les CT ; aucune route ni page de suivi n'est encore exposée. La politique de confidentialité devra expliquer comment demander la suppression des données.
Milestone 2D: signed callback validation is internal only. Do not register callback URLs until integration and real tests are complete.

## Lot 3A / Paramètres natifs
Le groupe Facebook Login dans Settings déclare l'activation (désactivée par défaut), l'identifiant de l'application Meta et son secret chiffré. Aucun paramètre bloquant ; garder le fournisseur désactivé jusqu'à la qualification complète. La future URI de retour est l'origine HTTPS App configurée par Setup suivie de /facebook-login/callback. Un changement de réglage invalide les autorisations en cours après raccordement. L'inscription native avec confirmation email reste nécessaire avant association.
Native Settings declare enablement (off by default), Meta App ID and encrypted App Secret. Keep disabled until the module is fully qualified; no public login route exists yet. Registration and email confirmation remain native.

Lot 3B : le fournisseur interne utilise les comptes App existants et confirmés ; aucun bouton ni parcours de départ public n'est encore disponible. Maintenir désactivé jusqu'aux CT.

Milestone 3B: native provider integration is internal; keep disabled until full qualification.

Lot 3C.2 : les routes sont définies dans la branche de qualification uniquement. Ne pas publier la recette, ni activer le fournisseur, tant que les tests assemblés et réels et l'internationalisation ne sont pas validés.

Milestone 3C.2: draft HTTP endpoints exist; do not publish or enable before full qualification and translation.

Lot 3D.2 : panneau Sécurité App et parcours navigateur en qualification. Les CT Meta, le raccordement hôte, les callbacks de suppression et les libellés Settings bilingues restent requis avant activation.

Milestone 3D.2: the App security panel and browser flows are under qualification. Keep disabled until real tests, host integration, deletion callbacks and bilingual Settings are qualified.

### Isolation Tracking / Tracking isolation
FR : les traceurs facultatifs, y compris Meta Pixel, ne doivent jamais être exécutés sur le retour Facebook Login, même si l'utilisateur a consenti. La préférence de consentement existante n'est pas supprimée. Le test navigateur assemblé est en qualification et le raccordement hôte définitif reste requis.
EN: optional trackers, including Meta Pixel, must never execute on the Facebook Login callback, even after consent. Existing consent preferences are preserved. The assembled browser test is under qualification; final host integration is still required.

FR : ne pas configurer les URLs de notification Meta à ce stade. Le stockage des reçus est en qualification ; aucun callback public n'est encore disponible.

EN: do not configure Meta notification URLs yet. Receipt storage is under qualification; no public notification endpoint is available.

FR : le traitement interne des notifications Facebook ne supprime ni le compte SymSvel ni ses données métier. Un fournisseur désactivé reste traitable tant que ses credentials sont valides. Ne pas enregistrer les URLs Meta avant la qualification des endpoints et de la politique de rotation/purge.
EN: internal notifications erase provider-specific data only, never the SymSvel account or business records. Disabled login remains processable with valid credentials. Do not configure Meta callback URLs until HTTP, key rotation and cleanup qualification.

## URLs de qualification / Qualification URLs
FR : après validation finale uniquement, déclarer sur le domaine Back HTTPS /apiopen/facebook-login/deauthorize et /apiopen/facebook-login/data-deletion. La page de suivi est générée automatiquement depuis l'origine Back Setup ; aucun paramètre d'URL fourni par un client n'est accepté. Ne jamais consigner les payloads Meta ou les codes de confirmation dans les journaux serveur/proxy/APM. Garder les credentials valides pour traiter les demandes même si le login est désactivé. Un retry après rotation de secret peut nécessiter un traitement manuel. Le nettoyage périodique reste à intégrer ; ne pas publier ni activer.
EN: only after final validation, configure the HTTPS Back deauthorize and data-deletion URLs. Receipt URLs use the trusted Setup origin. Redact request bodies, receipt codes and query strings from logs. Keep valid callback credentials even when login is disabled; key rotation may require manual retry handling. Periodic cleanup and live CT are pending.

FR : le lot 4A qualifie un Back jetable ; les URLs ne sont à configurer que dans une application Meta de test après validation de l'assemblage. EN: milestone 4A qualifies a disposable Back. Configure only an authorized test app once the integrated environment is validated.

## Nettoyage périodique / Periodic cleanup
FR : configurer explicitement le cron du serveur après validation et installation du module, par exemple toutes les heures, sous le compte de service Back, dans le répertoire backend : `php bin/console symsvel:facebook-login:cleanup --batch-size=1000 --locale=fr --no-interaction`. Adapter cadence et taille au volume ; si la limite est atteinte, prévoir des passages supplémentaires. Aucune purge de comptes ni d'associations. Surveiller le code de sortie et les compteurs ; ne jamais journaliser de données OAuth. EN: explicitly schedule the same bounded Symfony command on the Back server (e.g. hourly, `--locale=en`), adjust cadence and batch size to volume, monitor exit codes, rerun safely if necessary. No account erasure or automatic scheduler installation.

FR : lors d'une rotation du secret Meta, une signature antérieure est refusée ; un reçu déjà émis reste consultable. Après rotation du secret local, un ancien reçu demeure consultable mais un retry non reconstructible retourne une erreur sans nouveau traitement. Prévoir un traitement manuel des demandes non acquittées. Une tentative de connexion démarrée avant ou dans la même seconde qu'une nouvelle association doit être relancée. EN: previous Meta signatures are rejected after key rotation; completed receipts remain queryable. Local key rotation can make a retry non-reconstructible without replaying the erasure. Handle unacknowledged requests manually; restart an attempt that predates or shares the association second.

## Retrait / Removal
FR : dissocier les comptes via le profil natif, désactiver Facebook Login, arrêter les écritures et les callbacks Meta, laisser expirer les reçus encore valides. `facebook-login.removal.linked_accounts` = associations restantes ; `facebook-login.removal.enabled` = fournisseur encore actif ; `facebook-login.removal.active_receipts` = reçus non expirés. Ne pas supprimer manuellement les tables ni contourner la garde. Retrait via CLI native après validation/publication. EN: unlink all accounts using native profile, disable Facebook Login, quiesce writes and Meta callbacks, wait for outstanding receipts to expire. Diagnostic codes above indicate remaining links, enabled provider or unexpired receipts respectively. Do not bypass the guard or manually drop tables. Native CLI removal only after publication and validation.

FR : maintenir les horloges Back synchronisées (NTP) sur tous les workers ; une autorisation expirée pendant une attente doit être relancée. EN: keep all Back worker clocks synchronized; restart an authorization that expires while waiting.

## Paramètres bilingues / Bilingual settings

FR : l'accordéon Facebook et ses trois paramètres suivent la langue du BO via les dictionnaires natifs FR/EN, repli EN. Les valeurs et secrets restent propriétaires de Settings. Aucun bouton de connexion Facebook dans le BO. Les codes techniques de retrait ci-dessus sont conservés selon l'ADR 0012 du socle.

EN: the Facebook accordion and three setting labels use native BO FR/EN dictionaries with English fallback. Settings owns values and secrets. No Facebook sign-in button in BO. The above technical removal codes remain stable under foundation ADR 0012.
