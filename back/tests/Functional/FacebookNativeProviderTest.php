<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Tests\Functional;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SymSvel\Module\Auth\Token\TokenSubject;
use SymSvel\Module\Auth\Identity\AppCredentialConfirmation;
use SymSvel\Module\Auth\Identity\AuthenticatedTokenResolver;
use SymSvel\Module\Auth\Identity\ContextIdentityProvider;
use SymSvel\Module\Auth\Identity\PasswordResetLimiter;
use SymSvel\Module\Auth\Identity\AppFactorConfirmation;
use SymSvel\Module\Auth\Identity\ExternalAppLogin;
use SymSvel\Module\Auth\Identity\ExternalAppProviders;
use SymSvel\Module\Auth\Identity\PasswordLogin;
use SymSvel\Module\TwoFactor\Service\RecoveryCodeService;
use SymSvel\Module\TwoFactor\Service\SecretCipher;
use SymSvel\Module\TwoFactor\Service\TotpService;
use SymSvel\Module\TwoFactor\Service\TwoFactorManager;
use SymSvel\Module\TwoFactor\Service\TwoFactorSettingDefinitionProvider;
use SymSvel\Module\Auth\Identity\SecondFactorChallenge;
use SymSvel\Module\Auth\Identity\SecondFactorVerified;
use SymSvel\Module\Auth\Schema\AuthTokenSchema;
use SymSvel\Module\Auth\Schema\PasswordResetLimitSchema;
use SymSvel\Module\Auth\Token\AccessTokenVerifier;
use SymSvel\Module\Auth\Token\DbalTokenStore;
use SymSvel\Module\Auth\Token\TokenIssuer;
use SymSvel\Module\Auth\Token\TokenFactory;
use SymSvel\Module\FacebookLogin\Identity\FacebookProfile;
use SymSvel\Module\FacebookLogin\Callback\FacebookRevocationFence;
use SymSvel\Module\FacebookLogin\Callback\FacebookNotificationProcessor;
use SymSvel\Module\FacebookLogin\Callback\FacebookReceiptOrigin;
use SymSvel\Module\FacebookLogin\Controller\FacebookNotificationController;
use Symfony\Component\Translation\Translator;
use Symfony\Component\Translation\Loader\ArrayLoader;
use SymSvel\Module\FacebookLogin\Callback\FacebookCallbackReceipts;
use SymSvel\Module\Users\Service\InactiveUsers;
use SymSvel\Module\Users\Auth\UserIdentityProvider;
use SymSvel\Module\Users\Entity\User;
use SymSvel\Module\FacebookLogin\Authorization\FacebookAttemptStore;
use SymSvel\Module\FacebookLogin\Authorization\FacebookAuthorizationFlow;
use SymSvel\Module\FacebookLogin\Identity\FacebookExternalProvider;
use SymSvel\Module\FacebookLogin\Identity\FacebookIdentityStore;
use SymSvel\Module\FacebookLogin\Identity\FacebookSecurityContributor;
use SymSvel\Module\FacebookLogin\OAuth\FacebookIdentity;
use SymSvel\Module\FacebookLogin\OAuth\FacebookOAuthClient;
use SymSvel\Module\FacebookLogin\Settings\FacebookLoginSettingProvider;
use SymSvel\Module\FacebookLogin\Settings\FacebookLoginSettings;
use SymSvel\Module\Settings\Entity\Setting;
use SymSvel\Module\Settings\Repository\SettingRepository;
use SymSvel\Module\Settings\Service\SettingKeyQualifier;
use SymSvel\Module\Settings\Service\SettingManager;
use SymSvel\Module\Settings\Service\SettingRegistry;
use SymSvel\Module\Settings\Service\SettingSecretCipher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use SymSvel\Module\Auth\Browser\TrustedAppOrigin;
use SymSvel\Module\FacebookLogin\Controller\FacebookLoginController;
use SymSvel\Module\FacebookLogin\Controller\FacebookProfileController;

final class FacebookNativeProviderTest extends TestCase
{
    private Connection $db;
    private FacebookAttemptStore $attempts;
    private FacebookIdentityStore $identities;
    private FacebookLoginSettings $settings;
    private SettingManager $manager;
    private UserIdentityProvider $status;
    private \DateTimeImmutable $now;
    private \Symfony\Component\Clock\MockClock $clock;
    private const PROOF = 'ppppppppppppppppppppppppppppppppppppppppppp';

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement('PRAGMA foreign_keys = ON');
        $schema = new Schema();
        AuthTokenSchema::apply($schema);
        PasswordResetLimitSchema::apply($schema);
        $root = dirname(__DIR__, 3);
        foreach ([
            $root.'/vendor/symsvel-framework/module-users/Migration/' => ['20200101000230', '20261115000002', '20261117000002', '20261127134501', '20261128101501'],
            $root.'/Migration/' => ['20261130090000', '20261130090001', '20261130090002', '20261130090003', '20261130090004', '20261130090005'],
        ] as $directory => $versions) {
            foreach ($versions as $version) {
                require_once $directory.'Version'.$version.'.php';
                $class = 'DoctrineMigrations\\Version'.$version;
                (new $class($this->db, new NullLogger()))->up($schema);
            }
        }
        foreach (['20200101000900', '20261129110001'] as $version) {
            require_once $root.'/vendor/symsvel-framework/module-two-factor/Migration/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            (new $class($this->db, new NullLogger()))->up($schema);
        }
        foreach ($schema->toSql($this->db->getDatabasePlatform()) as $sql) {
            $this->db->executeStatement($sql);
        }
        $orm = ORMSetup::createAttributeMetadataConfiguration([
            dirname((new \ReflectionClass(User::class))->getFileName()),
            dirname((new \ReflectionClass(Setting::class))->getFileName()),
        ], true);
        $orm->enableNativeLazyObjects(true);
        $em = new EntityManager($this->db, $orm);
        (new SchemaTool($em))->createSchema([$em->getClassMetadata(Setting::class)]);
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($em);
        $definitions = new SettingRegistry([]);
        $definitions->registerOwned(new FacebookLoginSettingProvider(), 'facebook-login', new SettingKeyQualifier());
        $definitions->registerOwned(new TwoFactorSettingDefinitionProvider(), 'two-factor', new SettingKeyQualifier());
        $this->manager = new SettingManager($definitions, new SettingRepository($registry), $em, new SettingSecretCipher('facebook-settings-fixture-secret'));
        foreach (['enabled' => '1', 'app_id' => '123', 'app_secret' => str_repeat('a', 32)] as $key => $value) {
            $this->manager->set('facebook-login.'.$key, $value);
        }
        $this->manager->flush();
        $this->settings = new FacebookLoginSettings($this->manager, 'https://app.example.test');
        $this->status = new UserIdentityProvider($em);
        $this->attempts = new FacebookAttemptStore($this->db, str_repeat('s', 32));
        $this->identities = new FacebookIdentityStore($this->db);
        $this->now = new \DateTimeImmutable('@2000');
        $this->clock = new \Symfony\Component\Clock\MockClock($this->now);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->close();
        }
    }

    private function user(int $id): void
    {
        $this->db->insert('symsvel_users', [
            'id' => $id, 'email' => 'local'.$id.'@example.org', 'password_hash' => password_hash('local-fixture-password', PASSWORD_ARGON2ID),
            'enabled' => true, 'created_at' => '2026-11-30 00:00:00', 'email_verified_at' => '2026-11-30 00:00:00',
        ]);
    }

    private function link(int $id, string $subject = '456'): void
    {
        $identity = FacebookIdentity::fromInspectedProfile('123', $subject, ['id' => $subject], false);
        self::assertNotNull($identity);
        $this->db->transactional(fn () => $this->identities->attach($identity, $id, $this->now->modify('-1 second')));
    }

    private function flow(string $subject = '456', int $exchanges = 1): FacebookAuthorizationFlow
    {
        $responses = [];
        for ($i = 0; $i < $exchanges; ++$i) {
            array_push($responses,
            new MockResponse('{"access_token":"fixture","token_type":"bearer"}'),
            new MockResponse(json_encode(['data' => ['app_id' => '123', 'type' => 'USER', 'is_valid' => true,
                'user_id' => $subject, 'expires_at' => 3000, 'data_access_expires_at' => 4000,
                'scopes' => ['public_profile', 'email']]], JSON_THROW_ON_ERROR)),
            new MockResponse(json_encode(['id' => $subject, 'email' => 'local1@example.org'], JSON_THROW_ON_ERROR)),
            );
        }
        $http = new MockHttpClient($responses);
        return new FacebookAuthorizationFlow($this->attempts, new FacebookOAuthClient($http));
    }

    private function provider(string $subject = '456'): FacebookExternalProvider
    {
        return new FacebookExternalProvider($this->db, $this->status, $this->settings,
            $this->flow($subject), $this->attempts, $this->identities, $this->clock);
    }

    private function state(int $offset = 0): string
    {
        $snapshot = $this->settings->current();
        self::assertNotNull($snapshot);
        $attempt = $this->attempts->start(self::PROOF, $snapshot->fingerprint(), '127.0.0.1', $this->now->modify('+'.$offset.' seconds'));
        self::assertNotNull($attempt);
        return $attempt->state;
    }

    public function testExistingIdentityOnlyAndNativeGrantRevalidation(): void
    {
        $this->user(1);
        $provider = $this->provider();
        self::assertNull($provider->redeem('code', $this->state(), self::PROOF, $this->now));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_users'));
        $this->link(1);
        $provider = $this->provider();
        $state = $this->state(10);
        $now = $this->now->modify('+10 seconds');
        $grant = $provider->redeem('code', $state, self::PROOF, $now);
        self::assertNotNull($grant);
        self::assertSame('facebook', $grant->provider);
        self::assertEquals(new TokenSubject('app', 1), $grant->subject);
        self::assertNull($provider->redeem('code', $state, self::PROOF, $now));
        self::assertFalse($provider->allows($grant->subject, $grant->reference, $now));
        $this->db->transactional(function () use ($provider, $grant, $now): void {
            self::assertTrue($this->status->lockActive($grant->subject));
            self::assertTrue($provider->allows($grant->subject, $grant->reference, $now));
            self::assertFalse($provider->allows(new TokenSubject('bo', 1), $grant->reference, $now));
            self::assertFalse($provider->allows($grant->subject, $grant->reference, $now->modify('+300 seconds')));
        });
        $this->manager->set('facebook-login.enabled', '0');
        $this->manager->flush();
        $this->manager->set('facebook-login.enabled', '1');
        $this->manager->flush();
        self::assertFalse($this->db->transactional(fn () => $provider->allows($grant->subject, $grant->reference, $now)));
    }

    public function testProfileRequiresPasswordFactorAndExactOwnerAndRevokesSessionsOnUnlink(): void
    {
        $this->user(1);
        $this->user(2);
        $owners = new ContextIdentityProvider([$this->status]);
        $tokens = new DbalTokenStore($this->db);
        $access = new AccessTokenVerifier($tokens);
        $factor = new class implements AppFactorConfirmation {
            public function begin(TokenSubject $subject, \DateTimeImmutable $now): ?SecondFactorChallenge { throw new \LogicException('No login.'); }
            public function complete(string $context, string $challenge, string $code, \DateTimeImmutable $now): ?SecondFactorVerified { throw new \LogicException('No login.'); }
            public function confirmAppFactor(TokenSubject $subject, ?string $code, \DateTimeImmutable $now): bool { return $code === '123456'; }
        };
        $confirmation = new AppCredentialConfirmation($access, $tokens, $owners, new PasswordResetLimiter($this->db, str_repeat('k', 32)), [$factor]);
        $makeProfile = fn () => new FacebookProfile(new AuthenticatedTokenResolver($access, $owners), $confirmation, $tokens,
            $this->settings, $this->attempts, $this->flow(), $this->identities, new FacebookSecurityContributor($this->db, $this->attempts), new FacebookRevocationFence($this->db), $this->clock);
        $issuer = new TokenIssuer($tokens, new TokenFactory());
        $session = $issuer->issue(new TokenSubject('app', 1), $this->now)->access->raw;
        $other = $issuer->issue(new TokenSubject('app', 2), $this->now)->access->raw;
        $profile = $makeProfile();
        self::assertSame(['enabled' => true, 'linked' => false], $profile->status($session, $this->now));
        $start = function (FacebookProfile $profile, \DateTimeImmutable $at) use ($session): string {
            $url = $profile->start($session, self::PROOF, '127.0.0.1', $at);
            self::assertNotNull($url);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $params);
            return $params['state'];
        };
        $ip = '127.0.0.1';
        $password = 'local-fixture-password';
        $state = $start($profile, $this->now);
        self::assertFalse($profile->complete($other, 'code', $state, self::PROOF, $password, '123456', $ip, $this->now));
        self::assertFalse($profile->complete($session, 'code', $state, self::PROOF, 'wrong-password', '123456', $ip, $this->now));
        self::assertFalse($this->identities->hasIdentity(1));
        self::assertFalse($profile->complete($session, 'code', $state, self::PROOF, $password, '123456', $ip, $this->now));

        $profile = $makeProfile();
        $later = $this->now->modify('+61 seconds');
        $state = $start($profile, $later);
        self::assertFalse($profile->complete($session, 'code', $state, self::PROOF, $password, null, $ip, $later));
        self::assertFalse($this->identities->hasIdentity(1));

        $profile = $makeProfile();
        $later = $this->now->modify('+122 seconds');
        $state = $start($profile, $later);
        self::assertTrue($profile->complete($session, 'code', $state, self::PROOF, $password, '123456', $ip, $later));
        self::assertSame(['enabled' => true, 'linked' => true], $profile->status($session, $later));
        self::assertNull($profile->start($session, self::PROOF, $ip, $later));
        self::assertFalse($profile->complete($session, 'code', $state, self::PROOF, $password, '123456', $ip, $later));

        $this->manager->set('facebook-login.enabled', '0');
        $this->manager->flush();
        $later = $this->now->modify('+183 seconds');
        self::assertSame(['enabled' => false, 'linked' => true], $profile->status($session, $later));
        self::assertFalse($profile->unlink($session, $password, null, $ip, $later));
        // A failed factor still reserves the native sensitive-action quota.
        // A correct factor cannot bypass the same 30-second owner / 10-second IP bucket.
        self::assertFalse($profile->unlink($session, $password, '123456', $ip, $later->modify('+1 second')));
        self::assertTrue($this->identities->hasIdentity(1));
        self::assertNotNull($access->verify($session, 'app', $later->modify('+1 second')));

        // Advance the injected clock beyond both fixed windows; no sleep or quota reset.
        $unlinkAt = $later->modify('+31 seconds');
        self::assertTrue($profile->unlink($session, $password, '123456', $ip, $unlinkAt));
        self::assertFalse($this->identities->hasIdentity(1));
        self::assertNull($access->verify($session, 'app', $unlinkAt));
        self::assertNotNull($access->verify($other, 'app', $unlinkAt));
    }

    private function request(string $path, array $payload = [], ?string $access = null, string $origin = 'https://app.example.test', string $contentType = 'application/json'): Request
    {
        $server = ['CONTENT_TYPE' => $contentType, 'HTTP_ORIGIN' => $origin, 'REMOTE_ADDR' => '127.0.0.1'];
        if ($access !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$access;
        }
        return Request::create('https://api.example.test'.$path, 'POST', [], [], [], $server, json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function assertTechnicalResponse(JsonResponse $response, int $status, ?string $error = null): array
    {
        self::assertSame($status, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        $data = json_decode((string) $response->getContent(), true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        if ($error !== null) {
            self::assertSame(['error' => ['code' => $error]], $data);
        }
        self::assertFalse($response->headers->has('Set-Cookie'));
        return $data;
    }

    public function testLoginControllerAcceptsOnlyTrustedOriginAndExactPayload(): void
    {
        $controller = new FacebookLoginController(new TrustedAppOrigin('prod', 'https://app.example.test'), $this->settings, $this->flow());
        $start = '/apiopen/facebook-login/start';
        $status = '/apiopen/facebook-login/status';
        $body = ['browser_proof' => self::PROOF];
        $this->assertTechnicalResponse($controller->status($this->request($status, origin: 'https://other.example.test')), 403, 'forbidden');
        $this->assertTechnicalResponse($controller->start($this->request($start, $body, origin: 'https://other.example.test')), 403, 'forbidden');
        $this->assertTechnicalResponse($controller->start($this->request($start, $body, contentType: 'application/json-invalid')), 400, 'invalid_request');
        $this->assertTechnicalResponse($controller->start($this->request($start, $body + ['redirect_uri' => 'https://other.example.test'])), 400, 'invalid_request');
        $this->assertTechnicalResponse($controller->start($this->request($start, ['browser_proof' => 'bad'])), 400, 'invalid_request');
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_facebook_login_attempts'));
        self::assertSame(['enabled' => true], $this->assertTechnicalResponse($controller->status($this->request($status)), 200));
        $started = $this->assertTechnicalResponse($controller->start($this->request($start, $body)), 200);
        self::assertSame(['authorization_url'], array_keys($started));
        self::assertSame('www.facebook.com', parse_url($started['authorization_url'], PHP_URL_HOST));
        parse_str((string) parse_url($started['authorization_url'], PHP_URL_QUERY), $query);
        self::assertSame('https://app.example.test/facebook-login/callback', $query['redirect_uri']);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/D', $query['state']);
        self::assertArrayNotHasKey('client_secret', $query);
        $this->manager->set('facebook-login.enabled', '0');
        $this->manager->flush();
        self::assertSame(['enabled' => false], $this->assertTechnicalResponse($controller->status($this->request($status)), 200));
        $this->assertTechnicalResponse($controller->start($this->request($start, $body)), 409, 'unavailable');
    }

    public function testProfileControllerEnforcesAppBearerAndRejectsUnexpectedFields(): void
    {
        $this->user(1);
        $owners = new ContextIdentityProvider([$this->status]);
        $tokens = new DbalTokenStore($this->db);
        $access = new AccessTokenVerifier($tokens);
        $confirmation = new AppCredentialConfirmation($access, $tokens, $owners, new PasswordResetLimiter($this->db, str_repeat('k', 32)));
        $profile = new FacebookProfile(new AuthenticatedTokenResolver($access, $owners), $confirmation, $tokens,
            $this->settings, $this->attempts, $this->flow(), $this->identities, new FacebookSecurityContributor($this->db, $this->attempts), new FacebookRevocationFence($this->db), $this->clock);
        $controller = new FacebookProfileController(new TrustedAppOrigin('prod', 'https://app.example.test'), $profile);
        $issuer = new TokenIssuer($tokens, new TokenFactory());
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $session = $issuer->issue(new TokenSubject('app', 1), $now)->access->raw;
        $bo = $issuer->issue(new TokenSubject('bo', 1), $now)->access->raw;
        $path = '/api/facebook-login/profile/';
        foreach (['status', 'start', 'complete', 'unlink'] as $method) {
            $this->assertTechnicalResponse($controller->$method($this->request($path.$method, access: $session, origin: 'https://other.example.test')), 403, 'forbidden');
            $this->assertTechnicalResponse($controller->$method($this->request($path.$method)), 401, 'unauthorized');
        }
        $this->assertTechnicalResponse($controller->status($this->request($path.'status', access: $bo)), 401, 'unauthorized');
        self::assertSame(['enabled' => true, 'linked' => false], $this->assertTechnicalResponse($controller->status($this->request($path.'status', access: $session)), 200));
        $this->assertTechnicalResponse($controller->start($this->request($path.'start', ['browser_proof' => self::PROOF, 'user_id' => 2], $session)), 400, 'invalid_request');
        $this->assertTechnicalResponse($controller->complete($this->request($path.'complete', ['code' => 'code'], $session)), 400, 'invalid_request');
        $this->assertTechnicalResponse($controller->unlink($this->request($path.'unlink', ['password' => 'local-fixture-password', 'factor_code' => null, 'user_id' => 2], $session)), 400, 'invalid_request');
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_facebook_login_attempts'));
        self::assertFalse($this->identities->hasIdentity(1));
    }

    private function signedNotification(string $subject, int $issuedAt): string
    {
        $encode = static fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $payload = $encode(json_encode(['algorithm' => 'HMAC-SHA256', 'user_id' => $subject, 'issued_at' => $issuedAt], JSON_THROW_ON_ERROR));
        return $encode(hash_hmac('sha256', $payload, str_repeat('a', 32), true)).'.'.$payload;
    }

    public function testNotificationOnDisabledProviderAndOwnerPreservesLocalAccountAndOtherSessions(): void
    {
        $this->user(1);
        $this->user(2);
        $this->link(1);
        $this->link(2, '789');
        $tokens = new DbalTokenStore($this->db);
        $issuer = new TokenIssuer($tokens, new TokenFactory());
        $access = new AccessTokenVerifier($tokens);
        $first = $issuer->issue(new TokenSubject('app', 1), $this->now)->access->raw;
        $second = $issuer->issue(new TokenSubject('app', 2), $this->now)->access->raw;
        $snapshot = $this->settings->current();
        self::assertNotNull($snapshot);
        self::assertNotNull($this->attempts->start(self::PROOF, $snapshot->fingerprint(), '127.0.0.1', $this->now, 'link', 1));
        $this->db->update('symsvel_users', ['enabled' => false], ['id' => 1]);
        $this->manager->set('facebook-login.enabled', '0');
        $this->manager->flush();
        $fences = new FacebookRevocationFence($this->db);
        $receipts = new FacebookCallbackReceipts($this->db, str_repeat('s', 32));
        $processor = new FacebookNotificationProcessor($this->db, $tokens, new InactiveUsers($this->db), $this->settings,
            $this->identities, $this->attempts, $receipts, $fences, $this->clock);
        $now = $this->now->modify('+10 seconds');
        $raw = $this->signedNotification('456', $now->getTimestamp());
        self::assertNull($processor->process('invalid', $now));
        $code = $processor->process($raw, $now);
        self::assertNotNull($code);
        self::assertTrue($receipts->isComplete($code, $now));
        self::assertFalse($this->identities->hasIdentity(1));
        self::assertTrue($this->identities->hasIdentity(2));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_facebook_login_attempts WHERE user_id = 1'));
        self::assertNull($access->verify($first, 'app', $now));
        self::assertNotNull($access->verify($second, 'app', $now));
        self::assertSame(2, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_users'));
        self::assertSame('local1@example.org', $this->db->fetchOne('SELECT email FROM symsvel_users WHERE id = 1'));
        self::assertSame($code, $processor->process($raw, $now));
        $identity = FacebookIdentity::fromInspectedProfile('123', '456', ['id' => '456'], false);
        self::assertNotNull($identity);
        $this->db->transactional(fn () => $this->identities->attach($identity, 1, $now->modify('+20 seconds')));
        self::assertSame($code, $processor->process($raw, $now->modify('+21 seconds')));
        self::assertTrue($this->identities->hasIdentity(1));
        $old = $this->signedNotification('456', $now->getTimestamp() + 1);
        self::assertNotNull($processor->process($old, $now->modify('+21 seconds')));
        self::assertTrue($this->identities->hasIdentity(1));
        $rotated = new FacebookNotificationProcessor($this->db, $tokens, new InactiveUsers($this->db), $this->settings,
            $this->identities, $this->attempts, new FacebookCallbackReceipts($this->db, str_repeat('t', 32)), $fences, $this->clock);
        self::assertNull($rotated->process($raw, $now->modify('+21 seconds')));
        self::assertTrue($this->identities->hasIdentity(1));
    }

    public function testNotificationBeforeAssociationFencesOnlyOlderLinkAttempts(): void
    {
        $this->user(1);
        $snapshot = $this->settings->current();
        self::assertNotNull($snapshot);
        $fences = new FacebookRevocationFence($this->db);
        $tokens = new DbalTokenStore($this->db);
        $processor = new FacebookNotificationProcessor($this->db, $tokens, new InactiveUsers($this->db), $this->settings,
            $this->identities, $this->attempts, new FacebookCallbackReceipts($this->db, str_repeat('s', 32)), $fences, $this->clock);
        $old = $this->attempts->start(self::PROOF, $snapshot->fingerprint(), '127.0.0.1', $this->now, 'link', 1);
        self::assertNotNull($old);
        $now = $this->now->modify('+10 seconds');
        self::assertNotNull($processor->process($this->signedNotification('456', $now->getTimestamp()), $now));
        self::assertTrue($this->attempts->consume($old->state, self::PROOF, $snapshot->fingerprint(), $now, 'link', 1));
        $hash = FacebookIdentityStore::scopedKey('123', '456');
        $this->db->transactional(function () use ($fences, $hash, $old, $snapshot, $now): void {
            self::assertSame($now->getTimestamp(), $fences->blockedBefore($hash, $now));
            self::assertNull($fences->blockedBefore(FacebookIdentityStore::scopedKey('123', '789'), $now));
            self::assertFalse($this->attempts->finishLink($old->state, self::PROOF, $snapshot->fingerprint(), 1, $hash, $now, $fences->blockedBefore($hash, $now)));
        });
        $later = $now->modify('+11 seconds');
        $new = $this->attempts->start(self::PROOF, $snapshot->fingerprint(), '127.0.0.1', $later, 'link', 1);
        self::assertNotNull($new);
        self::assertTrue($this->attempts->consume($new->state, self::PROOF, $snapshot->fingerprint(), $later, 'link', 1));
        self::assertTrue($this->db->transactional(fn () => $this->attempts->finishLink($new->state, self::PROOF, $snapshot->fingerprint(), 1, $hash, $later, $fences->blockedBefore($hash, $later))));
        self::assertSame(1, $fences->cleanup($now->modify('+301 seconds')));
    }

    public function testNotificationDuringLinkExchangeCannotResurrectAnOldAttempt(): void
    {
        $this->user(1);
        $owners = new ContextIdentityProvider([$this->status]);
        $tokens = new DbalTokenStore($this->db);
        $access = new AccessTokenVerifier($tokens);
        $session = (new TokenIssuer($tokens, new TokenFactory()))->issue(new TokenSubject('app', 1), $this->now)->access->raw;
        $fences = new FacebookRevocationFence($this->db);
        $processor = new FacebookNotificationProcessor($this->db, $tokens, new InactiveUsers($this->db), $this->settings,
            $this->identities, $this->attempts, new FacebookCallbackReceipts($this->db, str_repeat('s', 32)), $fences, $this->clock);
        $at = $this->now->modify('+10 seconds');
        $calls = 0;
        $http = new MockHttpClient(function () use (&$calls, $processor, $at): MockResponse {
            ++$calls;
            self::assertFalse($this->db->isTransactionActive());
            if ($calls === 1) {
                self::assertNotNull($processor->process($this->signedNotification('456', $at->getTimestamp()), $at));
                return new MockResponse('{"access_token":"fixture","token_type":"bearer"}');
            }
            if ($calls === 2) {
                return new MockResponse(json_encode(['data' => ['app_id' => '123', 'type' => 'USER', 'is_valid' => true,
                    'user_id' => '456', 'expires_at' => 3000, 'data_access_expires_at' => 4000,
                    'scopes' => ['public_profile', 'email']]], JSON_THROW_ON_ERROR));
            }
            return new MockResponse('{"id":"456"}');
        });
        $confirmation = new AppCredentialConfirmation($access, $tokens, $owners,
            new PasswordResetLimiter($this->db, str_repeat('k', 32)), []);
        $makeProfile = fn (FacebookAuthorizationFlow $flow) => new FacebookProfile(
            new AuthenticatedTokenResolver($access, $owners), $confirmation, $tokens, $this->settings, $this->attempts,
            $flow, $this->identities, new FacebookSecurityContributor($this->db, $this->attempts), $fences, $this->clock);
        $profile = $makeProfile(new FacebookAuthorizationFlow($this->attempts, new FacebookOAuthClient($http)));
        $url = $profile->start($session, self::PROOF, '127.0.0.1', $this->now);
        self::assertNotNull($url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertFalse($profile->complete($session, 'code', $query['state'], self::PROOF, 'local-fixture-password', null, '127.0.0.1', $this->now));
        self::assertSame(3, $calls);
        self::assertFalse($this->identities->hasIdentity(1));
        self::assertNotNull($access->verify($session, 'app', $at));
        $fresh = $makeProfile($this->flow());
        $later = $this->now->modify('+61 seconds');
        $url = $fresh->start($session, self::PROOF, '127.0.0.1', $later);
        self::assertNotNull($url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertTrue($fresh->complete($session, 'code', $query['state'], self::PROOF, 'local-fixture-password', null, '127.0.0.1', $later));
        self::assertTrue($this->identities->hasIdentity(1));
    }

    public function testLoginStartedBeforeReplacementAssociationCannotBindGrant(): void
    {
        $this->user(1);
        $this->link(1);
        $state = $this->state();
        $at = $this->now->modify('+10 seconds');
        $hash = FacebookIdentityStore::scopedKey('123', '456');
        $identity = FacebookIdentity::fromInspectedProfile('123', '456', ['id' => '456'], false);
        self::assertNotNull($identity);
        $this->db->transactional(function () use ($hash, $identity, $at): void {
            self::assertTrue($this->identities->detach($hash, 1));
            $this->attempts->eraseOwner(1);
            $this->identities->attach($identity, 1, $at);
        });
        self::assertNull($this->provider()->redeem('code', $state, self::PROOF, $at));
        self::assertNull($this->provider()->redeem('code', $this->state(10), self::PROOF, $at));
        self::assertNotNull($this->provider()->redeem('code', $this->state(20), self::PROOF, $this->now->modify('+20 seconds')));
    }

    public function testMetaSecretRotationRejectsOldSignatureAndPreservesCompletedReceipt(): void
    {
        $this->user(1);
        $this->link(1);
        $tokens = new DbalTokenStore($this->db);
        $receipts = new FacebookCallbackReceipts($this->db, str_repeat('s', 32));
        $processor = new FacebookNotificationProcessor($this->db, $tokens, new InactiveUsers($this->db), $this->settings,
            $this->identities, $this->attempts, $receipts, new FacebookRevocationFence($this->db), $this->clock);
        $old = $this->signedNotification('456', $this->now->getTimestamp());
        $receipt = $processor->process($old, $this->now);
        self::assertNotNull($receipt);
        $this->manager->set('facebook-login.app_secret', str_repeat('b', 32));
        $this->manager->flush();
        $later = $this->now->modify('+20 seconds');
        self::assertNull($processor->process($old, $later));
        self::assertTrue($receipts->isComplete($receipt, $later));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_facebook_login_receipts'));
        $identity = FacebookIdentity::fromInspectedProfile('123', '456', ['id' => '456'], false);
        self::assertNotNull($identity);
        $this->db->transactional(fn () => $this->identities->attach($identity, 1, $later));
        $this->manager->set('facebook-login.app_secret', str_repeat('a', 32));
        $this->manager->flush();
        self::assertSame($receipt, $processor->process($old, $later));
        self::assertTrue($this->identities->hasIdentity(1));
    }

    public function testExpiredAttemptCannotBindAfterDelayedMetaExchange(): void
    {
        $this->user(1);
        $this->link(1);
        $state = $this->state();
        $calls = 0;
        $http = new MockHttpClient(function () use (&$calls): MockResponse {
            ++$calls;
            if ($calls === 1) {
                $this->clock->sleep(301);
                return new MockResponse('{"access_token":"fixture","token_type":"bearer"}');
            }
            if ($calls === 2) {
                return new MockResponse(json_encode(['data' => ['app_id' => '123', 'type' => 'USER', 'is_valid' => true,
                    'user_id' => '456', 'expires_at' => 3000, 'data_access_expires_at' => 4000,
                    'scopes' => ['public_profile', 'email']]], JSON_THROW_ON_ERROR));
            }
            return new MockResponse('{"id":"456"}');
        });
        $provider = new FacebookExternalProvider($this->db, $this->status, $this->settings,
            new FacebookAuthorizationFlow($this->attempts, new FacebookOAuthClient($http)), $this->attempts, $this->identities, $this->clock);
        self::assertNull($provider->redeem('code', $state, self::PROOF, $this->now));
        self::assertSame(3, $calls);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_facebook_login_attempts WHERE grant_subject_hash IS NOT NULL'));
        self::assertTrue($this->identities->hasIdentity(1));
    }

    public function testExpiredGrantCannotUseStaleAuthRequestTime(): void
    {
        $this->user(1);
        $this->link(1);
        $provider = $this->provider();
        $grant = $provider->redeem('code', $this->state(), self::PROOF, $this->now);
        self::assertNotNull($grant);
        $this->clock->sleep(301);
        self::assertFalse($this->db->transactional(function () use ($provider, $grant): bool {
            self::assertTrue($this->status->lockActive($grant->subject));
            return $provider->allows($grant->subject, $grant->reference, $this->now);
        }));
    }

    public function testExpiredNotificationCannotUseStaleRequestTime(): void
    {
        $this->user(1);
        $this->link(1);
        $tokens = new DbalTokenStore($this->db);
        $processor = new FacebookNotificationProcessor($this->db, $tokens, new InactiveUsers($this->db), $this->settings,
            $this->identities, $this->attempts, new FacebookCallbackReceipts($this->db, str_repeat('s', 32)),
            new FacebookRevocationFence($this->db), $this->clock);
        $raw = $this->signedNotification('456', $this->now->getTimestamp());
        $this->clock->sleep(86401);
        self::assertNull($processor->process($raw, $this->now));
        self::assertTrue($this->identities->hasIdentity(1));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_facebook_login_receipts'));
    }

    public function testMetaHttpNotificationsAndBilingualStatusWithoutIdentityDisclosure(): void
    {
        $this->user(1);
        $this->link(1);
        $tokens = new DbalTokenStore($this->db);
        $receipts = new FacebookCallbackReceipts($this->db, str_repeat('s', 32));
        $processor = new FacebookNotificationProcessor($this->db, $tokens, new InactiveUsers($this->db), $this->settings,
            $this->identities, $this->attempts, $receipts, new FacebookRevocationFence($this->db), $this->clock);
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->setFallbackLocales(['en']);
        $root = dirname(__DIR__, 2).'/translations/';
        $en = require $root.'facebook_login.en.php';
        $fr = require $root.'facebook_login.fr.php';
        self::assertSame(array_keys($en), array_keys($fr));
        foreach (['en' => $en, 'fr' => $fr] as $locale => $messages) {
            foreach ($messages as $message) self::assertNotSame('', trim($message));
            $translator->addResource('array', $messages, $locale, 'facebook_login');
        }
        $controller = new FacebookNotificationController($processor, $receipts, new FacebookReceiptOrigin('https://api.example.test'), $translator);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $signed = $this->signedNotification('456', $now->getTimestamp());
        $post = static fn (string $path, string $raw, string $type = 'application/x-www-form-urlencoded', string $origin = 'https://untrusted-host.example'): Request =>
            Request::create($origin.$path, 'POST', [], [], [], ['CONTENT_TYPE' => $type], $raw);
        $path = '/apiopen/facebook-login/data-deletion';
        $this->assertTechnicalResponse($controller->deletion($post($path, 'signed_request='.$signed, origin: 'http://api.example.test')), 503, 'unavailable');
        $this->assertTechnicalResponse($controller->deletion($post($path, 'signed_request='.$signed.'&signed_request='.$signed)), 400, 'invalid_request');
        $this->assertTechnicalResponse($controller->deletion($post($path, 'signed_request='.$signed.'&user_id=1')), 400, 'invalid_request');
        $this->assertTechnicalResponse($controller->deletion($post($path, 'signed_request='.$signed, 'application/json')), 400, 'invalid_request');
        $this->assertTechnicalResponse($controller->deletion($post($path, 'signed_request=a.b')), 409, 'unavailable');
        self::assertTrue($this->identities->hasIdentity(1));
        $result = $this->assertTechnicalResponse($controller->deletion($post($path, 'signed_request='.$signed)), 200);
        $code = $result['confirmation_code'];
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $code);
        self::assertSame('https://api.example.test/apiopen/facebook-login/deletion-status?code='.$code, $result['url']);
        self::assertFalse($this->identities->hasIdentity(1));
        self::assertSame($result, $this->assertTechnicalResponse($controller->deletion($post($path, 'signed_request='.$signed)), 200));
        self::assertSame(['status' => 'completed'], $this->assertTechnicalResponse($controller->deauthorize($post('/apiopen/facebook-login/deauthorize', 'signed_request='.$signed)), 200));
        foreach (['fr-FR' => 'fr', 'en-US' => 'en', 'de-DE' => 'en'] as $language => $locale) {
            $response = $controller->status(Request::create($result['url'], 'GET', [], [], [], ['HTTP_ACCEPT_LANGUAGE' => $language]));
            self::assertSame(200, $response->getStatusCode());
            self::assertSame($locale, $response->headers->get('Content-Language'));
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
            self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
            self::assertStringContainsString("default-src 'none'", $response->headers->get('Content-Security-Policy'));
            self::assertStringContainsString(($locale === 'fr' ? $fr : $en)['receipt.completed'], $response->getContent());
            self::assertStringNotContainsString($code, $response->getContent());
            self::assertStringNotContainsString('local1@example.org', $response->getContent());
            self::assertFalse($response->headers->has('Set-Cookie'));
        }
        $unknown = $controller->status(Request::create('https://api.example.test/apiopen/facebook-login/deletion-status?code='.str_repeat('0', 64)));
        self::assertSame(404, $unknown->getStatusCode());
        self::assertStringContainsString($en['receipt.unavailable'], $unknown->getContent());
        self::assertSame(404, $controller->status(Request::create('https://api.example.test/apiopen/facebook-login/deletion-status?code[]=x'))->getStatusCode());
        self::assertSame(503, $controller->status(Request::create('http://api.example.test/apiopen/facebook-login/deletion-status?code='.$code))->getStatusCode());
    }

    public function testNativeExternalLoginWithRealTotpAndOneUseRecoveryCode(): void
    {
        $this->user(1);
        $this->link(1);
        $this->manager->set('two-factor.app_required', '1');
        $this->manager->flush();
        $owners = new ContextIdentityProvider([$this->status]);
        $tokens = new DbalTokenStore($this->db);
        $issuer = new TokenIssuer($tokens, new TokenFactory());
        $provider = new FacebookExternalProvider($this->db, $owners, $this->settings,
            $this->flow('456', 4), $this->attempts, $this->identities, $this->clock);
        $providers = new ExternalAppProviders([$provider]);
        $factor = new TwoFactorManager($this->db, $this->manager, new TotpService(),
            new SecretCipher('fixture-totp-crypto'), new RecoveryCodeService(), $owners, $issuer, $providers);
        $login = new PasswordLogin($owners, $issuer, [$factor]);
        $external = new ExternalAppLogin($login, $providers);
        $count = fn (): int => (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_auth_access_tokens');
        $begin = function (int $offset) use ($external): SecondFactorChallenge {
            $now = $this->now->modify('+'.$offset.' seconds');
            $state = $this->state($offset);
            $challenge = $external->login('facebook', 'fixture-code', $state, self::PROOF, $now);
            self::assertInstanceOf(SecondFactorChallenge::class, $challenge);
            self::assertNull($external->login('facebook', 'fixture-code', $state, self::PROOF, $now));
            return $challenge;
        };

        $first = $begin(0);
        self::assertTrue($first->enrollmentRequired);
        self::assertSame(0, $count());
        $this->manager->set('facebook-login.enabled', '0');
        $this->manager->flush();
        $this->manager->set('facebook-login.enabled', '1');
        $this->manager->flush();
        self::assertNull($login->completeSecondFactor('app', $first->challenge,
            self::fixtureTotp((string) $first->totpSecret, $this->now->getTimestamp()), $this->now));
        self::assertSame(0, $count());
        self::assertSame(0, (int) $this->db->fetchOne('SELECT enabled FROM symsvel_2fa_accounts'));

        $second = $begin(30);
        $at = $this->now->modify('+30 seconds');
        self::assertTrue($second->enrollmentRequired);
        self::assertSame(0, $count());
        $totp = self::fixtureTotp((string) $second->totpSecret, $at->getTimestamp());
        $session = $login->completeSecondFactor('app', $second->challenge, $totp, $at);
        self::assertNotNull($session);
        self::assertCount(8, $session->recoveryCodes);
        self::assertSame(1, $count());
        self::assertNotNull((new AccessTokenVerifier($tokens))->verify($session->tokens->access->raw, 'app', $at));
        self::assertNull($login->completeSecondFactor('app', $second->challenge, $totp, $at));

        $third = $begin(60);
        self::assertFalse($third->enrollmentRequired);
        self::assertSame(1, $count());
        $recovery = $session->recoveryCodes[0];
        self::assertNotNull($login->completeSecondFactor('app', $third->challenge, $recovery, $this->now->modify('+60 seconds')));
        self::assertSame(2, $count());
        $fourth = $begin(90);
        self::assertNull($login->completeSecondFactor('app', $fourth->challenge, $recovery, $this->now->modify('+90 seconds')));
        self::assertSame(2, $count());
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_users'));
    }

    private static function fixtureTotp(string $secret, int $time): string
    {
        $bits = '';
        foreach (str_split($secret) as $char) {
            $bits .= str_pad(decbin((int) strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', $char)), 5, '0', STR_PAD_LEFT);
        }
        $key = '';
        foreach (str_split($bits, 8) as $chunk) {
            if (strlen($chunk) === 8) $key .= chr(bindec($chunk));
        }
        $counter = intdiv($time, 30);
        $hash = hash_hmac('sha1', pack('N2', ($counter >> 32) & 0xFFFFFFFF, $counter & 0xFFFFFFFF), $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $binary = unpack('Nvalue', substr($hash, $offset, 4))['value'] & 0x7FFFFFFF;
        return str_pad((string) ($binary % 1000000), 6, '0', STR_PAD_LEFT);
    }

    public function testNativeOwnerGuardAndErasureCascade(): void
    {
        $this->user(1);
        $this->user(2);
        $this->link(1);
        $this->link(2, '789');
        foreach ([
            ['enabled' => false],
            ['enabled' => true, 'email_verified_at' => null],
            ['email_verified_at' => '2026-11-30 00:00:00', 'anonymized_at' => '2026-11-30 00:00:00'],
        ] as $index => $values) {
            $this->db->update('symsvel_users', $values, ['id' => 1]);
            $offset = $index * 10;
            self::assertNull($this->provider()->redeem('code', $this->state($offset), self::PROOF, $this->now->modify('+'.$offset.' seconds')));
        }
        $snapshot = $this->settings->current();
        self::assertNotNull($snapshot);
        self::assertNotNull($this->attempts->start(self::PROOF, $snapshot->fingerprint(), '::1', $this->now, 'link', 1));
        self::assertNotNull($this->attempts->start(self::PROOF, $snapshot->fingerprint(), '127.0.0.2', $this->now, 'link', 2));
        $contributor = new FacebookSecurityContributor($this->db, $this->attempts);
        $this->db->transactional(fn () => $contributor->eraseAppPrincipal(1));
        self::assertFalse($this->identities->hasIdentity(1));
        self::assertTrue($this->identities->hasIdentity(2));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_facebook_login_attempts WHERE user_id = 1'));
        $this->db->delete('symsvel_users', ['id' => 2]);
        self::assertFalse($this->identities->hasIdentity(2));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_facebook_login_attempts WHERE user_id = 2'));
    }
}
