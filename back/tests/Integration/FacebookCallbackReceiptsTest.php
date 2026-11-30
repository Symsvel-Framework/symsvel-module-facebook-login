<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\FacebookLogin\Callback\FacebookCallbackReceipts;
use SymSvel\Module\FacebookLogin\Callback\FacebookSignedRequest;

final class FacebookCallbackReceiptsTest extends TestCase
{
    private FacebookTestDatabase $database;
    private Connection $db;
    private FacebookCallbackReceipts $receipts;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->database = new FacebookTestDatabase();
        $this->db = $this->database->connect();
        $this->database->migrate($this->db);
        $this->receipts = new FacebookCallbackReceipts($this->db, str_repeat('s', 32));
        $this->now = new \DateTimeImmutable('@2000');
    }

    protected function tearDown(): void
    {
        $this->database->clean($this->db);
    }

    private function event(string $subject = '456'): FacebookSignedRequest
    {
        $encode = static fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $secret = str_repeat('a', 32);
        $payload = $encode(json_encode(['algorithm' => 'HMAC-SHA256', 'user_id' => $subject, 'issued_at' => 2000], JSON_THROW_ON_ERROR));
        $event = FacebookSignedRequest::verify($encode(hash_hmac('sha256', $payload, $secret, true)).'.'.$payload, '123', $secret, $this->now, 86400);
        self::assertNotNull($event);
        return $event;
    }

    public function testAtomicOpaqueReceiptAndReplayAcrossInstances(): void
    {
        $event = $this->event();
        self::assertNull($this->receipts->existing($event, $this->now));
        $code = $this->db->transactional(fn () => $this->receipts->record($event, $this->now));
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $code);
        $other = new FacebookCallbackReceipts($this->db, str_repeat('s', 32));
        self::assertSame($code, $other->existing($event, $this->now));
        self::assertTrue($other->isComplete($code, $this->now));
        self::assertFalse($other->isComplete(str_repeat('0', 64), $this->now));
        self::assertFalse($other->isComplete('456', $this->now));
        self::assertNull($other->existing($this->event('789'), $this->now));
        $row = $this->db->fetchAssociative('SELECT * FROM symsvel_facebook_login_receipts');
        self::assertIsArray($row);
        $keys = array_keys($row);
        sort($keys);
        self::assertSame(['code_hash', 'event_hash', 'expires_at'], $keys);
        self::assertSame(hash('sha256', $code), $row['code_hash']);
        self::assertNotSame($event->fingerprint, $row['event_hash']);
        try {
            $this->db->transactional(fn () => $other->record($event, $this->now));
            self::fail('Duplicate envelope must roll back.');
        } catch (UniqueConstraintViolationException) {
            self::assertSame($code, $other->existing($event, $this->now));
        }
    }

    public function testRollbackDoesNotAcknowledgeAndExpiryIsBounded(): void
    {
        $event = $this->event();
        try {
            $this->db->transactional(function () use ($event): void {
                $this->receipts->record($event, $this->now);
                throw new \DomainException('Simulated failure.');
            });
            self::fail('Expected rollback.');
        } catch (\DomainException) {
            self::assertNull($this->receipts->existing($event, $this->now));
        }
        $code = $this->db->transactional(fn () => $this->receipts->record($event, $this->now));
        $expiry = $this->now->modify('+30 days');
        self::assertTrue($this->receipts->isComplete($code, $expiry->modify('-1 second')));
        self::assertFalse($this->receipts->isComplete($code, $expiry));
        self::assertSame(1, $this->receipts->cleanup($expiry, 1));
        self::assertSame(0, $this->receipts->cleanup($expiry, 1));
        $this->expectException(\InvalidArgumentException::class);
        $this->db->transactional(fn () => $this->receipts->record($event, $expiry));
    }

    public function testCannotRecordOutsideTransaction(): void
    {
        $this->expectException(\LogicException::class);
        $this->receipts->record($this->event(), $this->now);
    }
}
