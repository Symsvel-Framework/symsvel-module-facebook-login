<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\FacebookLogin\Identity\FacebookIdentityStore;
use SymSvel\Module\FacebookLogin\OAuth\FacebookIdentity;

final class FacebookIdentityStoreTest extends TestCase
{
    private FacebookTestDatabase $database;
    private Connection $db;
    private FacebookIdentityStore $store;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->database = new FacebookTestDatabase();
        $this->db = $this->database->connect();
        $this->database->migrate($this->db);
        $this->store = new FacebookIdentityStore($this->db);
        $this->now = new \DateTimeImmutable('@2000');
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->database->clean($this->db);
        }
    }

    private function identity(string $app = '123', string $subject = '456', string $email = 'mail@example.org'): FacebookIdentity
    {
        $identity = FacebookIdentity::fromInspectedProfile($app, $subject, ['id' => $subject, 'email' => $email], true);
        self::assertNotNull($identity);
        return $identity;
    }

    private function attach(FacebookIdentity $identity, int $owner): void
    {
        $this->db->transactional(fn () => $this->store->attach($identity, $owner, $this->now));
    }

    public function testScopeAndEmailIndependence(): void
    {
        $first = $this->identity();
        $otherApp = $this->identity('999');
        $otherSubject = $this->identity('123', '789');
        $this->attach($first, 10);
        self::assertSame(10, $this->store->owner($this->identity('123', '456', 'changed@example.org')));
        self::assertNull($this->store->owner($otherApp));
        self::assertNull($this->store->owner($otherSubject));
        $this->attach($otherApp, 20);
        self::assertSame(20, $this->store->owner($otherApp));
        self::assertTrue($this->store->hasIdentity(10));
        self::assertSame(10, $this->store->ownerByHash(FacebookIdentityStore::scopedKey('123', '456')));
        $row = $this->db->fetchAssociative('SELECT * FROM symsvel_facebook_login_identities WHERE user_id = ?', [10]);
        self::assertIsArray($row);
        self::assertSame(['linked_at', 'subject_hash', 'user_id'], (function (array $keys): array { sort($keys); return $keys; })(array_keys($row)));
        self::assertSame(FacebookIdentityStore::key($first), $row['subject_hash']);
        self::assertSame(2000, (int) $row['linked_at']);
    }

    public function testUniqueSubjectAndUniqueLocalOwner(): void
    {
        $first = $this->identity();
        $this->attach($first, 10);
        foreach ([[$first, 20], [$this->identity('999'), 10]] as [$identity, $owner]) {
            try {
                $this->attach($identity, $owner);
                self::fail('Duplicate association must not be accepted.');
            } catch (UniqueConstraintViolationException) {
                self::assertFalse($this->db->isTransactionActive());
            }
        }
        self::assertSame(10, $this->store->owner($first));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_facebook_login_identities'));
    }

    public function testMutationRequiresTransactionAndExactAssociation(): void
    {
        $first = $this->identity();
        $key = FacebookIdentityStore::key($first);
        foreach ([
            fn () => $this->store->attach($first, 10, $this->now),
            fn () => $this->store->detach($key, 10),
            fn () => $this->store->owner($first, true),
        ] as $operation) {
            try {
                $operation();
                self::fail('Owner transaction required.');
            } catch (\LogicException) {
                self::assertFalse($this->db->isTransactionActive());
            }
        }
        $this->attach($first, 10);
        $this->db->transactional(function () use ($first, $key): void {
            self::assertSame(10, $this->store->owner($first, true));
            self::assertTrue($this->store->hasIdentity(10, true));
            self::assertFalse($this->store->detach($key, 20));
            self::assertFalse($this->store->detach(str_repeat('a', 64), 10));
            self::assertTrue($this->store->detach($key, 10));
            self::assertFalse($this->store->detach($key, 10));
        });
        self::assertFalse($this->store->hasIdentity(10));
    }

    public function testFailedOwnerTransactionRollsBackAssociation(): void
    {
        $first = $this->identity();
        try {
            $this->db->transactional(function () use ($first): void {
                $this->store->attach($first, 10, $this->now);
                throw new \DomainException('Owner operation failed.');
            });
            self::fail('Expected rollback.');
        } catch (\DomainException) {
            self::assertNull($this->store->owner($first));
        }
        $this->attach($first, 10);
        try {
            $this->db->transactional(function () use ($first): void {
                self::assertTrue($this->store->detach(FacebookIdentityStore::key($first), 10));
                throw new \DomainException('Owner operation failed.');
            });
            self::fail('Expected rollback.');
        } catch (\DomainException) {
            self::assertSame(10, $this->store->owner($first));
        }
    }
}
