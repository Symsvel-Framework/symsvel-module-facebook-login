# Qualification Facebook Login / Local crash tests

## Préparation / Preparation

FR : utiliser un projet jetable et des comptes dédiés. Le compte Facebook fonctionnel annoncé par le mainteneur le 30 novembre permet d'envisager les CT, mais ne prouve ni l'accès à Meta for Developers ni l'autorisation d'une application de test. Ne pas publier les recettes, Satis ou les versions avant validation explicite.

EN: use disposable projects and test accounts. A working Facebook account does not establish developer-app access. Do not publish recipes, Satis packages or releases before explicit approval.

| Dépendance / Dependency | Référence de qualification / Qualification revision |
|---|---|
| Auth | 4470541a092508162e12ee525d4226599306525e |
| Settings | dae55b15855fd8cc63b802d58348eb0f3ef9cb8a |
| Users | 1e680f63152db63ebe29b1de01b76b4f2eeb9e45 |
| TwoFactor | 21a53b0fbf192651b8d3ba22b5439861626ef998 |
| App | d7969ca135a8252a3a7ae68cabb311a2801db539 |
| GDPR | da9cc767011b2957dd735c21560b46daa04074ea |
| Tracking | 341ab184562177697205f68d00f1cefeca92113a |
| Back | 185c4373f102fa707443b160aced84d9b2103251 |
| Tooling | 0a6076c446c57d6e4313791695239c0e75f0e4f3 |
| Google Login | 326010de661b2f05eede83573620b15b6fd4ac7a |
| Facebook Login | 6bdb61830ee4c339482eecb58951be09d7c35507 (CI 46430512352, 6/6) |

FR : la CI installe le graphe épinglé dans un Back jetable, sans Flex ni scripts Composer, à partir de la fixture de résolution native Back. Ces références ne sont pas des versions publiées. Le raccordement App définitif et les libellés Settings bilingues restent bloquants. Les sept migrations sont réservées dans le registre Tooling dev (6bac0cd ; QA à confirmer). Le CT installable via CLI reste à préparer après intégration des dépendances.

EN: the CI installs the pinned graph into a disposable Back with Flex and Composer scripts disabled. These are not released dependencies. Final host integration, bilingual Settings and the global seven-migration registry must pass its new QA before release. The actual CLI installation is still pending.

## Scénarios / Scenarios

| ID | Action FR / EN | Attendu / Expected |
|---|---|---|
| CT01 | Installation App, Setup et migrations / Install App, Setup, migrations | Fournisseur désactivé / Provider disabled |
| CT02 | Créer un compte local confirmé, associer Facebook depuis Sécurité / Register verified local account, link Facebook from Security | Mot de passe et facteur éventuel requis / Password and enabled factor required |
| CT03 | Connexion Facebook associée / Linked Facebook login | Session Auth native, compte unique / Native Auth session, one local account |
| CT04 | Facebook non associé, email identique / Unlinked Facebook, same email | Aucune création ni fusion / No account creation or merge |
| CT05 | Annulation, autre onglet, expiration, rejeu / Cancel, other tab, expiry, replay | Refus, URL nettoyée / Rejection, clean URL |
| CT06 | 2FA réelle, TOTP et secours / Real 2FA, TOTP and recovery | Aucun contournement / No bypass |
| CT07 | Désactiver/réactiver pendant une tentative / Toggle provider during attempt | Révision précédente invalide / Old revision invalid |
| CT08 | Consentement GA4 et Pixel, callback / Consent GA4 and Pixel, callback | Aucun SDK sur callback / No SDK on callback |
| CT09 | Dissociation avec erreurs puis succès, même désactivé / Unlink with errors then success, even disabled | Quotas, révocation du seul propriétaire / Quotas, owner-only revocation |
| CT10 | Désautorisation Meta / Meta deauthorization | Association effacée, compte local conservé / Link erased, local account preserved |
| CT11 | Suppression Meta et suivi FR/EN / Meta deletion and bilingual receipt | Reçu opaque, aucune donnée personnelle / Opaque receipt, no personal data |
| CT12 | Rejeu, ancienne notification et reliaison / Replay, old notification and relink | Aucune association récente supprimée à tort / No incorrect removal of newer association |
| CT13 | Anonymisation et suppression GDPR de comptes jetables / GDPR anonymization and deletion of test accounts | Associations et tentatives effacées / Links and attempts erased |
| CT14 | Coexistence Google et Facebook / Both providers installed | Deux parcours isolés, aucune interférence / Independent flows |
| CT15 | Retrait puis réinstallation CLI / CLI removal and reinstall | Aucun compte bloqué, aucune résurrection / No lockout or resurrection |

## Configuration Meta / Meta configuration

FR : après validation de l'assemblage, créer/configurer une application de test autorisée dans Meta for Developers. Le callback OAuth exact est l'origine App HTTPS + /facebook-login/callback. Les notifications utilisent l'origine Back HTTPS + /apiopen/facebook-login/deauthorize et /apiopen/facebook-login/data-deletion. Vérifier les exigences Meta actuelles avant le CT, notamment accès développeur, rôles de test, domaine et statut de l'application. Ne jamais transmettre les secrets dans le chat ou les logs.

EN: after assembly qualification, configure an authorized Meta developer test app. Use the exact HTTPS App callback and HTTPS Back notification URLs above. Verify current Meta developer and test-role requirements. Never disclose secrets or sensitive request bodies in logs or chat.

## État / Status

Aucun CT réel exécuté / No live CT performed. Les lots 4A à 4C.3 sont verts sur les références épinglées ; la distribution App, le retrait et la réinstallation natifs sont qualifiés dans un workspace jetable. Les gates restantes sont l'intégration sur dev, le raccordement App réel, Settings et diagnostics de retrait FR/EN, le contrôle du temps sous attente extrême et des courses HTTP, les CT mainteneur et la publication explicitement autorisée. Ne pas activer en production.

Correctif 4A : run 46406186927 invalide avant lancement des jobs, workflow reconstruit, qualification toujours en attente. EN: the failed workflow started no jobs; the corrected workflow requires a fresh run.

4A : CI verte, run 46407277226 (6/6). Lot 4B.1 : scénario Auth/TwoFactor réel ajouté, CI à qualifier ; transport Meta toujours simulé. EN: native Back CI passed, real Auth/TwoFactor service scenario added, pending QA; no live Meta test yet.

Correctif 4B.1 : validation Composer stricte conservée, référence TwoFactor contrôlée dans le lock CI. Nouvelle CI requise. EN: strict Composer validation retained; CI checks the resolved TwoFactor reference. Fresh QA required.

Correctif 4B.1 bis : échec d'authentification GitHub en résolution Composer (run 46408212378), driver Git natif et jeton CI en lecture dans les fixtures. CI complète à revalider. EN: GitHub authentication failure during resolution; CI-only Git transport and read token. Full QA pending.

4B.1 : CI verte 46409549769 (6/6). Lot 4B.2a : Google Login 3bcec9530b384435bc7c3e0ae5040bc63973a0b0 ajouté à l'assemblage Back isolé (46407646832 vert), tests de coexistence et anonymisation native en attente de CI. EN: dual-provider Back and native anonymization tests pending QA; no live provider exchange or full GDPR coordinator validation.

Correctif 4B.2a : checkout Google déplacé via clone Git local vers une racine disjointe, contrôlée avant résolution et démarrage du kernel. EN: separate canonical source roots prevent ambiguous Settings ownership. Dual-provider QA pending.

4B.2a : CI verte 46410756183 (6/6). 4B.2b : coexistence App ajoutée à la qualification navigateur ; CI en attente. EN: dual-provider Back green; combined browser scenarios pending QA. No live CT yet.

4B.2b : CI verte 46411392202 (6/6). 4B.3 : coordinateur GDPR natif et modes anonymize/delete dans le Back à deux fournisseurs, CI en attente. EN: real GDPR coordinator with both modes added; simulated notice confirmation, no outbound mail; QA pending.

4B.3 : CI verte 46412844053 (6/6). 4C.1 : commande de nettoyage native et bilingue, tests bornés quatre moteurs et smoke Back ajoutés ; CI en attente. CT : vérifier la commande sous le compte Back et la configuration cron explicite, sans données réelles dans les fixtures. EN: bounded maintenance command and tests pending QA; local explicit cron configuration remains a CT item.

4C.1 : CI verte 46424947693 (6/6). 4C.2a : Google 326010d (46424675712 vert), protection watermark/grant et tests rotation/concurrence, CI en attente. EN: latest qualified Google pin and notification safeguards; deterministic interleavings plus database contention, pending QA. Full HTTP contention and delayed worker timing remain unqualified.

4C.2a : CI verte 46427184481 (6/6). 4C.3 : parcours natif Google adapté à Facebook avec garde supplémentaire des reçus, distribution et contrôle FR/EN, trois refus, retrait/réinstallation et préservation de Google. CI à qualifier ; ne pas lancer de CT de retrait réel avec reçu valide. EN: full disposable native removal/reinstall path pending QA; stop callbacks and wait for receipt expiry before real removal. Global migration registration and shared integration remain pending.

Correctif 4C.3 : run 46428295815 interrompu au format des dictionnaires App ; FR/EN alignés sur le format natif Google, 26 clés conservées. EN: fixed native dictionary export syntax; full distribution/removal/reinstall CI pending.

## Point de qualification final de 4C.3 / Final 4C.3 qualification checkpoint

FR : CI 46430512352 verte (6/6), commit 6bdb618. Le job natif a terminé le cycle installation, distribution, trois refus et restauration, retrait, réinstallation, vérification des ressources et builds avec Google conservé. Le registre global est mis à jour sur Tooling dev 6bac0cd (48 versions, sept Facebook, CI à confirmer). Les dépendances de qualification restent épinglées : ne pas confondre ce nouveau registre documentaire avec une nouvelle version Tooling déjà qualifiée par Facebook. Les CT réels et les gates listées ci-dessus demeurent obligatoires.

EN: all six jobs passed on 6bdb618, including the disposable native distribution, refusal/rollback, removal/reinstall and retained Google build. Tooling dev registry updated separately at 6bac0cd (48 reserved versions, seven Facebook; QA pending). No change to the qualified Tooling pin. Live CT and shared integration gates remain mandatory.

4C.3 : commit documentaire 1dbf5e8 vert (46432084469). 4C.2b : horloge Symfony native et tests MockClock de délais extrêmes ; QA en attente. CT : vérifier les horloges synchronisées et les courses réelles. EN: fresh-clock revalidation and deterministic delayed-operation tests added; QA pending. Real HTTP contention remains to be qualified.

## Requalification sur dev / Integrated dev requalification

FR : les références feature précédentes restent un historique de qualification. Le job résout les dépendances intégrées `dev-dev`, contrôle les révisions et assemble Google dev `9bde3b3e5b06711d061d6a8c914765c063ad8c25` (QA 46472582463 verte) avec Facebook. App fournit nativement les deux callbacks ; aucun patch spécifique au callback Facebook. Les 26 clés App et quatre clés BO FR/EN Facebook, ainsi que les cinq clés BO Google, sont qualifiées. Les diagnostics techniques sont conformes à l'ADR 0012 du socle. Aucun CT réel ni distribution publiée n'est acquis par cette étape.

EN: prior feature pins are historical evidence. Qualify integrated dev dependencies, Google dev and the native App callback classifier; verify both providers' BO dictionaries and the complete lifecycle. Live CT and actual catalog distribution remain open.

## Régression du CT réel / Real CT regression

FR : CT association et connexion Choralys validés le 1er décembre avec le fragment Meta exact `#_=_`. Refaire CT02/CT03 sur installation vierge ; vérifier le nettoyage intégral de l'URL et la confirmation du mot de passe App en FR/EN. Les tests simulent ce fragment dans les deux parcours et refusent les fragments modifiés, le rejeu, la preuve invalide et l'expiration.

EN: Choralys linking/sign-in passed on December 1 with the exact Meta fragment `#_=_`. Repeat CT02/CT03 on a fresh install; check URL cleanup and FR/EN App password labels. Tests exercise both flows and reject modified fragments, replay, invalid proof and expiry.

## Graphe après CT Choralys / Post-Choralys CT graph

FR : requalification avec Users dev 9ba8652a600fd54a28310b6213a62bb33b5c5d52, Google Login dev 93d6efcb469bc553903fa300c17eed260760e9d2 et Back dev a0631db3b369c699ddf32643309f007cf2615408. Les marqueurs de credentials Users et la récupération native ne changent pas le contrat d'association Facebook : un compte local confirmé et un mot de passe utilisable restent obligatoires, notamment pour un compte initialement créé avec Google. Aucun ajout de dépendance runtime Facebook vers Google. Les tests de coexistence assemblent les versions actuelles.

EN: requalify against the Users, Google Login and Back dev revisions above. Native credential states and recovery do not change Facebook linking: a confirmed local account and a usable local password are required, including accounts initially created through Google. No Facebook-to-Google runtime dependency is introduced. Coexistence tests assemble the current revisions.

## Promotion stable / Stable promotion (2026-12-06)

FR : la qualification native de la branche de release utilise les tags stables publiés du socle et vérifie chaque version et SHA dans composer.lock. Les jobs autonomes vérifient également TwoFactor v1.0.3 et son SHA publié. Facebook et le candidat Google Login 604541b74eceed70dc34583397b83b5e7e305879 restent deux sources path disjointes et contrôlées à leur SHA exact tant que les deux modules ne sont pas publiés. Le cycle natif de refus, retrait, réinstallation et coexistence est conservé. La fixture historique de dev reste inchangée sur dev. CI et CT stables restent à valider.

EN: the release-branch native qualification uses published stable foundation tags and checks every version and source SHA in composer.lock. Standalone jobs also verify the published TwoFactor v1.0.3 tag and SHA. The two unpublished OAuth candidates use separate path repositories at their exact revisions, including the Google Login candidate above. Native refusal, removal, reinstall and coexistence checks are preserved. The historical dev fixture remains unchanged on dev. Stable CI and crash tests are still required.
