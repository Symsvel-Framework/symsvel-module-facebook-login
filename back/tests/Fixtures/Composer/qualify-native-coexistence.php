<?php

declare(strict_types=1);

use SymSvel\Module\Auth\Identity\ContextIdentityProvider;
use SymSvel\Module\Auth\Identity\ExternalAppGrant;
use SymSvel\Module\Auth\Identity\ExternalAppProviders;
use SymSvel\Module\Auth\Token\AccessTokenVerifier;
use SymSvel\Module\Auth\Token\AppPrincipalSecurityData;
use SymSvel\Module\Auth\Token\DbalTokenStore;
use SymSvel\Module\Auth\Token\TokenFactory;
use SymSvel\Module\Auth\Token\TokenIssuer;
use SymSvel\Module\Auth\Token\TokenSessionRevoker;
use SymSvel\Module\Auth\Token\TokenSubject;
use SymSvel\Module\FacebookLogin\Authorization\FacebookAttemptStore;
use SymSvel\Module\FacebookLogin\Authorization\FacebookAuthorizationFlow;
use SymSvel\Module\FacebookLogin\Callback\FacebookCallbackReceipts;
use SymSvel\Module\FacebookLogin\Callback\FacebookNotificationProcessor;
use SymSvel\Module\FacebookLogin\Callback\FacebookRevocationFence;
use SymSvel\Module\FacebookLogin\Identity\FacebookExternalProvider;
use SymSvel\Module\FacebookLogin\Identity\FacebookIdentityStore;
use SymSvel\Module\FacebookLogin\Identity\FacebookSecurityContributor;
use SymSvel\Module\FacebookLogin\OAuth\FacebookIdentity;
use SymSvel\Module\FacebookLogin\OAuth\FacebookOAuthClient;
use SymSvel\Module\FacebookLogin\Settings\FacebookLoginSettingProvider;
use SymSvel\Module\FacebookLogin\Settings\FacebookLoginSettings;
use SymSvel\Module\GoogleLogin\Authorization\GoogleAttemptStore;
use SymSvel\Module\GoogleLogin\Identity\GoogleAccountResolver;
use SymSvel\Module\GoogleLogin\Identity\GoogleExternalProvider;
use SymSvel\Module\GoogleLogin\Identity\GoogleIdentityStore;
use SymSvel\Module\GoogleLogin\Identity\GoogleSecurityContributor;
use SymSvel\Module\GoogleLogin\Oidc\GoogleIdentity;
use SymSvel\Module\GoogleLogin\Oidc\GoogleOidcClient;
use SymSvel\Module\GoogleLogin\Oidc\GoogleSignatureVerifier;
use SymSvel\Module\GoogleLogin\Settings\GoogleLoginSettingProvider;
use SymSvel\Module\GoogleLogin\Settings\GoogleLoginSettings;
use SymSvel\Module\Settings\Repository\SettingRepository;
use SymSvel\Module\Settings\Service\SettingKeyQualifier;
use SymSvel\Module\Settings\Service\SettingManager;
use SymSvel\Module\Settings\Service\SettingRegistry;
use SymSvel\Module\Settings\Service\SettingSecretCipher;
use SymSvel\Module\TwoFactor\Service\TwoFactorSecurityData;
use SymSvel\Module\Users\Auth\UserIdentityProvider;
use SymSvel\Module\Users\Auth\UserPasswordResetIdentity;
use SymSvel\Module\Users\Service\InactiveUsers;
use SymSvel\Module\Users\Service\UserAdministration;
use SymSvel\Module\Users\Service\UserAnonymization;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

// Only the native CI fixture; never run against a project's application database.
$root = realpath($argv[1] ?? '');
if ($root === false || !is_link($root.'/vendor/symsvel-framework/module-facebook-login') ||
    realpath($root.'/vendor/symsvel-framework/module-facebook-login') !== realpath(dirname(__DIR__, 4)) ||
    !is_link($root.'/vendor/symsvel-framework/module-google-login') ||
    getenv('APP_ENV') !== 'test' || getenv('DATABASE_URL') !== 'sqlite:///'.$root.'/var/qualification.sqlite' ||
    !is_file($root.'/var/qualification.sqlite') || getenv('SYMSVEL_APP_ORIGIN') !== 'https://app.qualification.test') {
    throw new RuntimeException('Disposable migrated dual-provider fixture required.');
}
require $root.'/vendor/autoload.php';
(new \Symfony\Component\Dotenv\Dotenv())->bootEnv($root.'/.env');
$kernel = new \App\Kernel('test', false);

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

try {
    $kernel->boot();
    $doctrine = $kernel->getContainer()->get('doctrine');
    $db = $doctrine->getConnection();
    $em = $doctrine->getManager();
    check((int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_users') === 0, 'Fixture must have no App users');
    $registry = new SettingRegistry([]);
    $registry->registerOwned(new GoogleLoginSettingProvider(), 'google-login', new SettingKeyQualifier());
    $registry->registerOwned(new FacebookLoginSettingProvider(), 'facebook-login', new SettingKeyQualifier());
    $manager = new SettingManager($registry, new SettingRepository($doctrine), $em, new SettingSecretCipher('qualification-only-not-a-production-secret'));
    foreach ([
        'facebook-login.enabled' => '1', 'facebook-login.app_id' => '123', 'facebook-login.app_secret' => str_repeat('a', 32),
        'google-login.enabled' => '1', 'google-login.client_id' => '123-abc.apps.googleusercontent.com',
        'google-login.client_secret' => 'fixture-secret', 'google-login.registration_enabled' => '0',
    ] as $key => $value) $manager->set($key, $value);
    $manager->flush();
    $fs = new FacebookLoginSettings($manager, 'https://app.qualification.test');
    $gs = new GoogleLoginSettings($manager, 'prod', 'https://app.qualification.test');
    $fc = $fs->current();
    $gc = $gs->current();
    check($fc !== null && $gc !== null, 'Independent native configurations required');
    $now = new DateTimeImmutable('2026-11-30T10:00:00Z');
    $activity = $now->modify('-13 months');
    $tokens = new DbalTokenStore($db);
    $revoker = new TokenSessionRevoker($tokens);
    $users = new UserAdministration($db, $revoker);
    $mailboxes = new UserPasswordResetIdentity($db);
    $owners = new ContextIdentityProvider([new UserIdentityProvider($em)]);
    $fa = new FacebookAttemptStore($db, str_repeat('s', 32));
    $ga = new GoogleAttemptStore($db, str_repeat('s', 32));
    $fi = new FacebookIdentityStore($db);
    $gi = new GoogleIdentityStore($db);
    $claims = static fn (string $subject, string $nonce, string $email): array => [
        'iss' => 'https://accounts.google.com', 'aud' => $gc->clientId, 'nonce' => $nonce,
        'sub' => $subject, 'iat' => $now->getTimestamp(), 'exp' => $now->getTimestamp() + 3600,
        'email' => $email, 'email_verified' => true,
    ];
    $ids = [];
    foreach (['456', '789'] as $subject) {
        $email = 'fixture'.$subject.'@gmail.com';
        $id = $users->create($email, 'fixture-only-password', $activity);
        $owner = new TokenSubject('app', $id);
        check($mailboxes->confirmEmail($owner, hash('sha256', $email), $activity), 'Fixture mailbox confirmation failed');
        $facebookIdentity = FacebookIdentity::fromInspectedProfile('123', $subject, ['id' => $subject], false);
        $googleIdentity = GoogleIdentity::fromVerifiedClaims($claims($subject, 'fixture', $email), $gc->clientId, 'fixture', $now);
        check($facebookIdentity !== null && $googleIdentity !== null, 'Invalid fixture identity');
        check(FacebookIdentityStore::key($facebookIdentity) !== GoogleIdentityStore::key($googleIdentity), 'Provider digests must differ');
        $db->transactional(function () use ($owners, $owner, $fi, $gi, $facebookIdentity, $googleIdentity, $activity): void {
            check($owners->lockActive($owner), 'Native owner lock failed');
            $fi->attach($facebookIdentity, $owner->id, $activity);
            $gi->attach($googleIdentity, $owner->id, $activity);
        });
        $ids[] = $id;
    }
    [$first, $other] = $ids;
    $owner = new TokenSubject('app', $first);
    $proof = str_repeat('p', 43);
    $fattempt = $fa->start($proof, $fc->fingerprint(), '127.0.0.1', $now);
    $gattempt = $ga->start($proof, $gc->fingerprint(), '127.0.0.1', $now);
    check($fattempt !== null && $gattempt !== null, 'Providers must reserve separate attempts and quotas');
    $fbHttp = new MockHttpClient([
        new MockResponse('{"access_token":"fixture","token_type":"bearer"}'),
        new MockResponse(json_encode(['data' => ['app_id' => '123', 'type' => 'USER', 'is_valid' => true,
            'user_id' => '456', 'expires_at' => $now->getTimestamp() + 3600,
            'data_access_expires_at' => $now->getTimestamp() + 3600, 'scopes' => ['public_profile', 'email']]], JSON_THROW_ON_ERROR)),
        new MockResponse('{"id":"456"}'),
    ]);
    $googleHttp = new MockHttpClient([new MockResponse('{"id_token":"fixture"}')]);
    $verifier = new class($claims('456', $gattempt->authorization->nonce, 'fixture456@gmail.com')) implements GoogleSignatureVerifier {
        public function __construct(private array $claims) {}
        public function verify(string $jwt, string $clientId): ?array { return $this->claims; }
    };
    $fp = new FacebookExternalProvider($db, $owners, $fs, new FacebookAuthorizationFlow($fa, new FacebookOAuthClient($fbHttp)), $fa, $fi);
    $gp = new GoogleExternalProvider($gs, $ga, new GoogleOidcClient($googleHttp, $verifier),
        new GoogleAccountResolver($db, $gi, $users, $mailboxes, $owners), $gi);
    $providers = new ExternalAppProviders([$gp, $fp]);
    check($providers->redeem('facebook', 'fixture', $gattempt->authorization->state, $proof, $now) === null, 'Google state accepted by Facebook');
    check($providers->redeem('google', 'fixture', $fattempt->state, $proof, $now) === null, 'Facebook state accepted by Google');
    check($fbHttp->getRequestsCount() === 0 && $googleHttp->getRequestsCount() === 0, 'Cross-provider rejection must precede exchange');
    $fg = $providers->redeem('facebook', 'fixture', $fattempt->state, $proof, $now);
    $gg = $providers->redeem('google', 'fixture', $gattempt->authorization->state, $proof, $now);
    check($fg !== null && $gg !== null && $fg->subject == $owner && $gg->subject == $owner, 'Both real providers must resolve the existing owner');
    $db->transactional(function () use ($providers, $owners, $owner, $fg, $gg, $now): void {
        check($owners->lockActive($owner), 'Native owner lock failed');
        check($providers->allows($fg, $now) && $providers->allows($gg, $now), 'Both grants should be valid');
        check(!$providers->allows(new ExternalAppGrant('google', $owner, $fg->reference), $now), 'Facebook grant accepted as Google');
        check(!$providers->allows(new ExternalAppGrant('facebook', $owner, $gg->reference), $now), 'Google grant accepted as Facebook');
    });
    $issuer = new TokenIssuer($tokens, new TokenFactory());
    $firstAccess = $issuer->issue($owner, $now)->access->raw;
    $otherAccess = $issuer->issue(new TokenSubject('app', $other), $now)->access->raw;
    $access = new AccessTokenVerifier($tokens);
    $encode = static fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    $payload = $encode(json_encode(['algorithm' => 'HMAC-SHA256', 'user_id' => '456', 'issued_at' => $now->getTimestamp()], JSON_THROW_ON_ERROR));
    $signed = $encode(hash_hmac('sha256', $payload, str_repeat('a', 32), true)).'.'.$payload;
    $processor = new FacebookNotificationProcessor($db, $tokens, new InactiveUsers($db), $fs, $fi, $fa,
        new FacebookCallbackReceipts($db, str_repeat('s', 32)), new FacebookRevocationFence($db));
    check($processor->process($signed, $now) !== null, 'Signed Facebook notification failed');
    check(!$fi->hasIdentity($first) && $gi->hasIdentity($first), 'Facebook deletion must preserve the Google association');
    check($fi->hasIdentity($other) && $gi->hasIdentity($other), 'Other owner must remain unaffected');
    check($access->verify($firstAccess, 'app', $now) === null && $access->verify($otherAccess, 'app', $now) !== null, 'Only target sessions must be revoked');
    $db->transactional(function () use ($providers, $owners, $owner, $fg, $gg, $now): void {
        check($owners->lockActive($owner), 'Native owner lock failed');
        check(!$providers->allows($fg, $now) && $providers->allows($gg, $now), 'Facebook erasure must not invalidate the Google grant');
    });
    // Native Users owner erasure invokes both registered security contributors.
    // Reattach a fresh fixture link to qualify complete owner anonymization.
    $newIdentity = FacebookIdentity::fromInspectedProfile('123', '456', ['id' => '456'], false);
    $db->transactional(function () use ($owners, $owner, $fi, $newIdentity, $now): void {
        check($owners->lockActive($owner), 'Native owner lock failed');
        $fi->attach($newIdentity, $owner->id, $now);
    });
    $security = new AppPrincipalSecurityData($db, [new FacebookSecurityContributor($db, $fa),
        new GoogleSecurityContributor($db), new TwoFactorSecurityData($db)]);
    $anonymizer = new UserAnonymization($db, $revoker, $security);
    check($anonymizer->anonymize($first, 'fixture456@gmail.com', $activity, $now, static fn (): bool => true), 'Native owner anonymization failed');
    check(!$fi->hasIdentity($first) && !$gi->hasIdentity($first), 'Native owner anonymization must erase both providers');
    check($fi->hasIdentity($other) && $gi->hasIdentity($other), 'Other owner must remain unaffected by anonymization');
    check($access->verify($otherAccess, 'app', $now) !== null, 'Other session must survive');
    check((int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_users') === 2, 'Anonymization must retain local accounts');
    check($fbHttp->getRequestsCount() === 3 && $googleHttp->getRequestsCount() === 1, 'Unexpected provider exchange count');
} finally {
    $kernel->shutdown();
}

echo "Real dual-provider services, cross-provider state/grant isolation, signed notification and native owner anonymization qualified.\n";
