<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Authorization;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use SymSvel\Module\FacebookLogin\OAuth\FacebookAuthorization;

/** Stores only digests and context, never authorization codes or access tokens. */
final readonly class FacebookAttemptStore
{
    private const TABLE = 'symsvel_facebook_login_attempts';
    private const TTL = 300;

    public function __construct(private Connection $db, #[\SensitiveParameter] private string $secret)
    {
        if (strlen($secret) < 16) {
            throw new \InvalidArgumentException('Facebook Login requires a strong application secret.');
        }
    }

    private function digest(string $purpose, #[\SensitiveParameter] string $value): string
    {
        return hash_hmac('sha256', "facebook-login\0".$purpose."\0".$value, $this->secret);
    }

    private static function valid(string $proof, string $configuration, string $mode, ?int $userId): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{43}$/D', $proof) === 1
            && preg_match('/^[a-f0-9]{64}$/D', $configuration) === 1
            && (($mode === 'login' && $userId === null) || ($mode === 'link' && $userId !== null && $userId > 0));
    }

    private function requireAutocommit(): void
    {
        if ($this->db->isTransactionActive()) {
            throw new \LogicException('Facebook authorization must commit before any remote exchange.');
        }
    }

    public function start(#[\SensitiveParameter] string $proof, string $configuration, string $clientIp, \DateTimeImmutable $now, string $mode = 'login', ?int $userId = null): ?FacebookAuthorization
    {
        if (!self::valid($proof, $configuration, $mode, $userId) || !filter_var($clientIp, FILTER_VALIDATE_IP)) {
            return null;
        }
        $this->requireAutocommit();
        $authorization = FacebookAuthorization::generate();
        $stamp = $now->getTimestamp();
        $ip = inet_pton($clientIp);
        if ($ip === false) {
            return null;
        }
        // IPv4-mapped IPv6 must share the IPv4 quota.
        if (strlen($ip) === 16 && substr($ip, 0, 12) === str_repeat("\0", 10)."\xff\xff") {
            $ip = substr($ip, 12);
        }
        $quota = $this->digest('quota', bin2hex($ip).':'.intdiv($stamp, 10));
        $this->cleanup($now);
        try {
            $this->db->insert(self::TABLE, [
                'state_hash' => $this->digest('state', $authorization->state),
                'proof_hash' => $this->digest('proof', $proof),
                'configuration_hash' => $configuration,
                'quota_hash' => $quota,
                'mode' => $mode,
                'user_id' => $userId,
                'expires_at' => $stamp + self::TTL,
                'consumed_at' => null,
            ]);
            return $authorization;
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /** Single autocommitted compare-and-set; no SELECT/UPDATE race or remote I/O in a transaction. */
    public function consume(#[\SensitiveParameter] string $state, #[\SensitiveParameter] string $proof, string $configuration, \DateTimeImmutable $now, string $mode = 'login', ?int $userId = null): bool
    {
        if (preg_match('/^[A-Za-z0-9_-]{43}$/D', $state) !== 1 || !self::valid($proof, $configuration, $mode, $userId)) {
            return false;
        }
        $this->requireAutocommit();
        $stamp = $now->getTimestamp();
        $sql = 'UPDATE '.self::TABLE.' SET consumed_at = ? WHERE state_hash = ? AND proof_hash = ? AND configuration_hash = ? AND mode = ? AND consumed_at IS NULL AND expires_at > ?';
        $params = [$stamp, $this->digest('state', $state), $this->digest('proof', $proof), $configuration, $mode, $stamp];
        if ($userId === null) {
            $sql .= ' AND user_id IS NULL';
        } else {
            $sql .= ' AND user_id = ?';
            $params[] = $userId;
        }
        return $this->db->executeStatement($sql, $params) === 1;
    }

    public function cleanup(\DateTimeImmutable $now, int $limit = 100): int
    {
        if ($limit < 1 || $limit > 1000) {
            throw new \InvalidArgumentException('Invalid cleanup batch.');
        }
        $stamp = $now->getTimestamp();
        $keys = $this->db->createQueryBuilder()->select('state_hash')->from(self::TABLE)
            ->where('expires_at <= :now')->setParameter('now', $stamp)
            ->orderBy('expires_at', 'ASC')->addOrderBy('state_hash', 'ASC')->setMaxResults($limit)
            ->executeQuery()->fetchFirstColumn();
        $deleted = 0;
        foreach ($keys as $key) {
            $deleted += $this->db->executeStatement('DELETE FROM '.self::TABLE.' WHERE state_hash = ? AND expires_at <= ?', [$key, $stamp]);
        }
        return $deleted;
    }
}
