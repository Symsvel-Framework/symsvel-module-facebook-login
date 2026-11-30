<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Tests\Integration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\FacebookLogin\Authorization\FacebookAttemptStore;

final class FacebookAttemptContentionTest extends TestCase
{
    private const SECRET = 'ssssssssssssssssssssssssssssssss';

    public function testConcurrentStartsAndConsumptionHaveOneWinnerEach(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('Process concurrency requires pcntl.');
        }

        $database = new FacebookTestDatabase(true);
        $db = $database->connect();
        try {
            $database->migrate($db);
            $db->close(); // Never fork with an open PDO connection.
            $now = new \DateTimeImmutable('@2000');
            $proof = str_repeat('p', 43);
            $config = str_repeat('a', 64);

            $start = static function (Connection $connection) use ($now, $proof, $config): ?string {
                return (new FacebookAttemptStore($connection, self::SECRET))->start($proof, $config, '127.0.0.1', $now)?->state;
            };
            [$first, $second] = $this->compete($database, $start);
            $winners = array_values(array_filter([$first, $second], static fn ($value) => $value !== null));
            self::assertCount(1, $winners, 'One quota reservation must win.');
            $state = $winners[0];
            self::assertIsString($state);

            $consume = static function (Connection $connection) use ($now, $proof, $config, $state): bool {
                return (new FacebookAttemptStore($connection, self::SECRET))->consume($state, $proof, $config, $now);
            };
            [$first, $second] = $this->compete($database, $consume);
            self::assertContains($first, [true, false]);
            self::assertSame(!$first, $second, 'Exactly one conditional consumption must win.');

            $db = $database->connect();
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_facebook_login_attempts WHERE consumed_at IS NOT NULL'));
            $store = new FacebookAttemptStore($db, self::SECRET);
            self::assertFalse($store->consume($state, $proof, $config, $now));
            self::assertNull($store->start($proof, $config, '127.0.0.1', $now));
        } finally {
            $database->clean($db);
        }
    }

    public function testConcurrentReceiptInsertionCommitsOnlyOnce(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('Process concurrency requires pcntl.');
        }
        $database = new FacebookTestDatabase(true);
        $db = $database->connect();
        try {
            $database->migrate($db);
            $db->close();
            $now = new \DateTimeImmutable('@2000');
            $encode = static fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
            $secret = str_repeat('a', 32);
            $payload = $encode(json_encode(['algorithm' => 'HMAC-SHA256', 'user_id' => '456', 'issued_at' => 2000], JSON_THROW_ON_ERROR));
            $event = \SymSvel\Module\FacebookLogin\Callback\FacebookSignedRequest::verify(
                $encode(hash_hmac('sha256', $payload, $secret, true)).'.'.$payload, '123', $secret, $now, 86400);
            self::assertNotNull($event);
            $record = static function (Connection $connection) use ($event, $now): ?string {
                $store = new \SymSvel\Module\FacebookLogin\Callback\FacebookCallbackReceipts($connection, self::SECRET);
                try {
                    return $connection->transactional(fn () => $store->record($event, $now));
                } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
                    return null;
                }
            };
            [$first, $second] = $this->compete($database, $record);
            $winners = array_values(array_filter([$first, $second], static fn ($value) => $value !== null));
            self::assertCount(1, $winners);
            $db = $database->connect();
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_facebook_login_receipts'));
            $receipts = new \SymSvel\Module\FacebookLogin\Callback\FacebookCallbackReceipts($db, self::SECRET);
            self::assertSame($winners[0], $receipts->existing($event, $now));
        } finally {
            $database->clean($db);
        }
    }

    /** Both contenders have independent live DB connections before the start signal. */
    private function compete(FacebookTestDatabase $database, \Closure $operation): array
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        self::assertIsArray($sockets);
        foreach ($sockets as $socket) {
            stream_set_timeout($socket, 15);
        }
        $pid = pcntl_fork();
        if ($pid === -1) {
            fclose($sockets[0]);
            fclose($sockets[1]);
            self::fail('Cannot fork database contender.');
        }
        if ($pid === 0) {
            fclose($sockets[0]);
            try {
                $child = $database->connect();
                fwrite($sockets[1], "ready\n");
                if (fgets($sockets[1]) !== "go\n") {
                    exit(2);
                }
                $result = $operation($child);
                $child->close();
                fwrite($sockets[1], json_encode(['result' => $result], JSON_THROW_ON_ERROR)."\n");
                fclose($sockets[1]);
                exit(0);
            } catch (\Throwable $error) {
                fwrite(STDERR, get_class($error).': '.$error->getMessage()."\n");
                exit(3);
            }
        }
        fclose($sockets[1]);
        $parent = null;
        $status = 0;
        try {
            $parent = $database->connect();
            self::assertSame("ready\n", fgets($sockets[0]));
            fwrite($sockets[0], "go\n");
            $first = $operation($parent);
            $message = fgets($sockets[0]);
            self::assertIsString($message, 'Child must respond within the bounded timeout.');
            $decoded = json_decode($message, true, 8, JSON_THROW_ON_ERROR);
            self::assertArrayHasKey('result', $decoded);
        } finally {
            $parent?->close();
            fclose($sockets[0]);
            pcntl_waitpid($pid, $status);
        }
        self::assertTrue(pcntl_wifexited($status));
        self::assertSame(0, pcntl_wexitstatus($status));
        return [$first, $decoded['result']];
    }
}
