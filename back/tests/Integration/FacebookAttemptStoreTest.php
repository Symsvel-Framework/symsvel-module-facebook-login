<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Tests\Integration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use SymSvel\Module\FacebookLogin\Authorization\FacebookAttemptStore;
use SymSvel\Module\FacebookLogin\Authorization\FacebookAuthorizationFlow;
use SymSvel\Module\FacebookLogin\OAuth\FacebookConfiguration;
use SymSvel\Module\FacebookLogin\OAuth\FacebookOAuthClient;

final class FacebookAttemptStoreTest extends TestCase
{
    private Connection $db;
    private FacebookTestDatabase $database;
    private FacebookAttemptStore $store;
    private \DateTimeImmutable $now;
    private string $proof;
    private string $fingerprint;

    protected function setUp(): void
    {
        $this->database = new FacebookTestDatabase();
        $this->db = $this->database->connect();
        $this->database->migrate($this->db);
        $this->store = new FacebookAttemptStore($this->db, str_repeat('s', 32));
        $this->now = new \DateTimeImmutable('@2000');
        $this->proof = str_repeat('p', 43);
        $this->fingerprint = str_repeat('a', 64);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->database->clean($this->db);
        }
    }

    public function testBindingQuotaAndSingleUse(): void
    {
        $a = $this->store->start($this->proof, $this->fingerprint, '127.0.0.1', $this->now);
        self::assertNotNull($a);
        self::assertNull($this->store->start($this->proof, $this->fingerprint, '::ffff:127.0.0.1', $this->now));
        self::assertFalse($this->store->consume($a->state, str_repeat('q', 43), $this->fingerprint, $this->now));
        self::assertFalse($this->store->consume($a->state, $this->proof, str_repeat('b', 64), $this->now));
        self::assertFalse($this->store->consume($a->state, $this->proof, $this->fingerprint, $this->now, 'link', 7));
        self::assertTrue($this->store->consume($a->state, $this->proof, $this->fingerprint, $this->now));
        self::assertFalse($this->store->consume($a->state, $this->proof, $this->fingerprint, $this->now));
        self::assertNull($this->store->start($this->proof, $this->fingerprint, '127.0.0.1', $this->now));
        $row = $this->db->fetchAssociative('SELECT * FROM symsvel_facebook_login_attempts');
        self::assertNotSame($a->state, $row['state_hash']);
        self::assertNotSame($this->proof, $row['proof_hash']);
        self::assertFalse($this->db->isTransactionActive());
    }

    public function testLinkOwnerExpiryAndCleanup(): void
    {
        $a = $this->store->start($this->proof, $this->fingerprint, '::1', $this->now, 'link', 7);
        self::assertNotNull($a);
        self::assertNull($this->store->start($this->proof, $this->fingerprint, '0:0:0:0:0:0:0:1', $this->now));
        self::assertFalse($this->store->consume($a->state, $this->proof, $this->fingerprint, $this->now, 'link', 8));
        self::assertFalse($this->store->consume($a->state, $this->proof, $this->fingerprint, $this->now));
        self::assertTrue($this->store->consume($a->state, $this->proof, $this->fingerprint, $this->now, 'link', 7));
        $b = $this->store->start($this->proof, $this->fingerprint, '127.0.0.1', $this->now);
        self::assertNotNull($b);
        $later = $this->now->modify('+300 seconds');
        self::assertFalse($this->store->consume($b->state, $this->proof, $this->fingerprint, $later));
        self::assertSame(1, $this->store->cleanup($later, 1));
        self::assertSame(1, $this->store->cleanup($later, 1));
        self::assertSame(0, $this->store->cleanup($later));
    }

    public function testCannotConsumeInsideCallerTransaction(): void
    {
        $a = $this->store->start($this->proof, $this->fingerprint, '127.0.0.1', $this->now);
        self::assertNotNull($a);
        $this->db->beginTransaction();
        try {
            $this->expectException(\LogicException::class);
            $this->store->consume($a->state, $this->proof, $this->fingerprint, $this->now);
        } finally {
            $this->db->rollBack();
        }
    }

    public function testGrantBoundToSpentStateProofOwnerConfigurationAndExpiry(): void
    {
        $attempt = $this->store->start($this->proof, $this->fingerprint, '127.0.0.1', $this->now);
        self::assertNotNull($attempt);
        $hash = str_repeat('b', 64);
        $bind = fn () => $this->store->bindGrant($attempt->state, $this->proof, $this->fingerprint, 7, $hash, $this->now);
        self::assertNull($this->db->transactional($bind));
        self::assertTrue($this->store->consume($attempt->state, $this->proof, $this->fingerprint, $this->now));
        $this->db->transactional(function () use ($attempt, $hash, $bind): void {
            self::assertNull($this->store->bindGrant($attempt->state, str_repeat('q', 43), $this->fingerprint, 7, $hash, $this->now));
            self::assertNull($this->store->bindGrant($attempt->state, $this->proof, str_repeat('c', 64), 7, $hash, $this->now));
            $ref = $bind();
            self::assertNotNull($ref);
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $ref);
            self::assertNull($bind());
            self::assertSame($hash, $this->store->grantIdentity($ref, 7, $this->fingerprint, $this->now));
            self::assertNull($this->store->grantIdentity($ref, 8, $this->fingerprint, $this->now));
            self::assertNull($this->store->grantIdentity($ref, 7, str_repeat('c', 64), $this->now));
            self::assertNull($this->store->grantIdentity($ref, 7, $this->fingerprint, $this->now->modify('+300 seconds')));
            $this->store->eraseOwner(7);
            self::assertNull($this->store->grantIdentity($ref, 7, $this->fingerprint, $this->now));
        });
        self::assertFalse($this->store->consume($attempt->state, $this->proof, $this->fingerprint, $this->now));
    }

    public function testLinkCannotBecomeLoginGrantAndCompletionRollsBack(): void
    {
        $attempt = $this->store->start($this->proof, $this->fingerprint, '127.0.0.1', $this->now, 'link', 7);
        self::assertNotNull($attempt);
        $hash = str_repeat('b', 64);
        $finish = fn () => $this->store->finishLink($attempt->state, $this->proof, $this->fingerprint, 7, $hash, $this->now);
        self::assertFalse($this->db->transactional($finish));
        self::assertTrue($this->store->consume($attempt->state, $this->proof, $this->fingerprint, $this->now, 'link', 7));
        try {
            $this->db->transactional(function () use ($attempt, $hash, $finish): void {
                self::assertNull($this->store->bindGrant($attempt->state, $this->proof, $this->fingerprint, 7, $hash, $this->now));
                self::assertFalse($this->store->finishLink($attempt->state, $this->proof, $this->fingerprint, 8, $hash, $this->now));
                self::assertTrue($finish());
                throw new \DomainException('Failed association.');
            });
            self::fail('Rollback expected.');
        } catch (\DomainException) {
            self::assertTrue($this->db->transactional($finish));
            self::assertFalse($this->db->transactional($finish));
        }
        $ref = $this->db->fetchOne('SELECT state_hash FROM symsvel_facebook_login_attempts');
        self::assertNull($this->db->transactional(fn () => $this->store->grantIdentity($ref, 7, $this->fingerprint, $this->now)));
    }

    public function testGrantOperationsRequireOwnerTransaction(): void
    {
        foreach ([
            fn () => $this->store->bindGrant($this->proof, $this->proof, $this->fingerprint, 7, $this->fingerprint, $this->now),
            fn () => $this->store->grantIdentity($this->fingerprint, 7, $this->fingerprint, $this->now),
            fn () => $this->store->finishLink($this->proof, $this->proof, $this->fingerprint, 7, $this->fingerprint, $this->now),
            fn () => $this->store->eraseOwner(7),
        ] as $operation) {
            try {
                $operation();
                self::fail('Owner transaction required.');
            } catch (\LogicException) {
                self::assertFalse($this->db->isTransactionActive());
            }
        }
    }

    public function testFlowSpendsStateBeforeRemoteFailureAndRejectsRevisionChange(): void
    {
        $calls = 0;
        $http = new MockHttpClient(function () use (&$calls): MockResponse {
            ++$calls;
            self::assertFalse($this->db->isTransactionActive());
            self::assertNotNull($this->db->fetchOne('SELECT consumed_at FROM symsvel_facebook_login_attempts'));
            return new MockResponse('{}', ['http_code' => 400]);
        });
        $flow = new FacebookAuthorizationFlow($this->store, new FacebookOAuthClient($http));
        $config = new FacebookConfiguration('123', str_repeat('a', 32), 'https://app.example.test');
        $revision = str_repeat('c', 64);
        $url = $flow->start($config, $revision, $this->proof, '127.0.0.1', $this->now);
        self::assertNotNull($url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);
        $state = $params['state'];
        self::assertNull($flow->complete($config, str_repeat('d', 64), $state, $this->proof, 'code', $this->now));
        self::assertSame(0, $calls);
        self::assertNull($flow->complete($config, $revision, $state, $this->proof, 'code', $this->now));
        self::assertSame(1, $calls);
        self::assertNull($flow->complete($config, $revision, $state, $this->proof, 'code', $this->now));
        self::assertSame(1, $calls);
    }
}
