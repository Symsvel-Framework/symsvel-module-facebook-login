<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Callback;

use Doctrine\DBAL\Connection;

/** Short-lived, pseudonymous fence against reattachment from a pre-notification attempt. */
final readonly class FacebookRevocationFence
{
    private const TABLE = 'symsvel_facebook_login_fences';

    public function __construct(private Connection $db) {}

    private function key(string $identityHash): string
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $identityHash)) {
            throw new \InvalidArgumentException('Invalid identity digest.');
        }
        return hash('sha256', "facebook-revocation\0".$identityHash);
    }

    /** Caller owns the current Settings lock; this serializes notification and link completion. */
    public function mark(string $identityHash, \DateTimeImmutable $now): void
    {
        if (!$this->db->isTransactionActive()) {
            throw new \LogicException('Fence requires a transaction.');
        }
        $key = $this->key($identityHash);
        // Settings serializes marks, but arrival timestamps can be out of order.
        $sql = 'SELECT blocked_before FROM '.self::TABLE.' WHERE subject_hash = ?';
        if (!$this->db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SQLitePlatform) {
            $sql .= ' FOR UPDATE';
        }
        $previous = $this->db->fetchOne($sql, [$key]);
        $stamp = max($now->getTimestamp(), $previous === false ? 0 : (int) $previous);
        $this->db->delete(self::TABLE, ['subject_hash' => $key]);
        $this->db->insert(self::TABLE, ['subject_hash' => $key, 'blocked_before' => $stamp, 'expires_at' => $stamp + 301]);
    }

    /** Under the same Settings lock as mark(). Link starts at/before the watermark are rejected. */
    public function blockedBefore(string $identityHash, \DateTimeImmutable $now): ?int
    {
        if (!$this->db->isTransactionActive()) {
            throw new \LogicException('Fence requires a transaction.');
        }
        $sql = 'SELECT blocked_before FROM '.self::TABLE.' WHERE subject_hash = ? AND expires_at > ?';
        if (!$this->db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SQLitePlatform) {
            $sql .= ' FOR UPDATE';
        }
        $value = $this->db->fetchOne($sql, [$this->key($identityHash), $now->getTimestamp()]);
        return $value === false ? null : (int) $value;
    }

    public function cleanup(\DateTimeImmutable $now, int $limit = 100): int
    {
        if ($limit < 1 || $limit > 1000) throw new \InvalidArgumentException('Invalid cleanup batch.');
        $stamp = $now->getTimestamp();
        $keys = $this->db->createQueryBuilder()->select('subject_hash')->from(self::TABLE)
            ->where('expires_at <= :now')->setParameter('now', $stamp)
            ->orderBy('expires_at', 'ASC')->addOrderBy('subject_hash', 'ASC')->setMaxResults($limit)
            ->executeQuery()->fetchFirstColumn();
        $deleted = 0;
        foreach ($keys as $key) {
            $deleted += $this->db->executeStatement('DELETE FROM '.self::TABLE.' WHERE subject_hash = ? AND expires_at <= ?', [$key, $stamp]);
        }
        return $deleted;
    }
}
