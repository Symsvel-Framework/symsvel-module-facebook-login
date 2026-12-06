<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Callback;

use Doctrine\DBAL\Connection;

/**
 * Internal completion receipts. Both Meta notification kinds share an envelope
 * namespace: the signature does not authenticate the endpoint or event type.
 * No receipt is an authorization to erase a local account.
 */
final readonly class FacebookCallbackReceipts
{
    private const TABLE = 'symsvel_facebook_login_receipts';
    public const RETENTION_SECONDS = 30 * 86400;

    public function __construct(private Connection $db, #[\SensitiveParameter] private string $secret)
    {
        if (strlen($secret) < 16) {
            throw new \InvalidArgumentException('Strong receipt secret required.');
        }
    }

    private function digest(string $purpose, string $fingerprint): string
    {
        return hash_hmac('sha256', "facebook-receipt\0".$purpose."\0".$fingerprint, $this->secret);
    }

    /** Stable envelope namespace survives a rotation of the local receipt secret. */
    private function eventKey(FacebookSignedRequest $event): string
    {
        return hash('sha256', "facebook-receipt-event\0".$event->fingerprint);
    }

    public function hasEvent(FacebookSignedRequest $event): bool
    {
        $sql = 'SELECT event_hash FROM '.self::TABLE.' WHERE event_hash = ?';
        if ($this->db->isTransactionActive() && !$this->db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SQLitePlatform) {
            $sql .= ' FOR UPDATE';
        }
        return $this->db->fetchOne($sql, [$this->eventKey($event)]) !== false;
    }

    /** Stable opaque code for an already completed, still retained envelope. */
    public function existing(FacebookSignedRequest $event, \DateTimeImmutable $now): ?string
    {
        $code = $this->digest('confirmation', $event->fingerprint);
        // Use a current locking read when the notification owns a transaction.
        // A prior consistent read may not see the winning receipt on MySQL.
        $sql = 'SELECT code_hash FROM '.self::TABLE.' WHERE event_hash = ? AND code_hash = ? AND expires_at > ?';
        if ($this->db->isTransactionActive() && !$this->db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SQLitePlatform) {
            $sql .= ' FOR UPDATE';
        }
        return $this->db->fetchOne($sql, [$this->eventKey($event), hash('sha256', $code), $now->getTimestamp()]) !== false ? $code : null;
    }

    /**
     * Call ONLY after the exact association, grants and sessions have been
     * treated in the same transaction. A duplicate insert must roll back the
     * ENTIRE transaction; do not catch the uniqueness exception inside it.
     * Never acknowledge until the outer commit has succeeded.
     */
    public function record(FacebookSignedRequest $event, \DateTimeImmutable $now): string
    {
        if (!$this->db->isTransactionActive()) {
            throw new \LogicException('Receipt requires the completed notification transaction.');
        }
        // Retention must outlast the maximum accepted signature age, including skew.
        if ($event->issuedAt > $now->getTimestamp() + 60 || $event->issuedAt < $now->getTimestamp() - 86400) {
            throw new \InvalidArgumentException('Expired callback envelope.');
        }
        $code = $this->digest('confirmation', $event->fingerprint);
        $this->db->insert(self::TABLE, [
            'event_hash' => $this->eventKey($event),
            'code_hash' => hash('sha256', $code),
            'expires_at' => $now->getTimestamp() + self::RETENTION_SECONDS,
        ]);
        return $code;
    }

    /** Only an opaque completion result; never disclose a local owner or Meta identifier. */
    public function isComplete(#[\SensitiveParameter] string $code, \DateTimeImmutable $now): bool
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $code)) {
            return false;
        }
        return $this->db->fetchOne('SELECT code_hash FROM '.self::TABLE.' WHERE code_hash = ? AND expires_at > ?',
            [hash('sha256', $code), $now->getTimestamp()]) !== false;
    }

    public function cleanup(\DateTimeImmutable $now, int $limit = 100): int
    {
        if ($limit < 1 || $limit > 1000) {
            throw new \InvalidArgumentException('Invalid cleanup batch.');
        }
        $stamp = $now->getTimestamp();
        $keys = $this->db->createQueryBuilder()->select('event_hash')->from(self::TABLE)
            ->where('expires_at <= :now')->setParameter('now', $stamp)
            ->orderBy('expires_at', 'ASC')->addOrderBy('event_hash', 'ASC')->setMaxResults($limit)
            ->executeQuery()->fetchFirstColumn();
        $deleted = 0;
        foreach ($keys as $key) {
            $deleted += $this->db->executeStatement('DELETE FROM '.self::TABLE.' WHERE event_hash = ? AND expires_at <= ?', [$key, $stamp]);
        }
        return $deleted;
    }
}
