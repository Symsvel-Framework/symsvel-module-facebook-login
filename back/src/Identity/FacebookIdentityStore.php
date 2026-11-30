<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use SymSvel\Module\FacebookLogin\OAuth\FacebookIdentity;

/**
 * Internal persistence only: a caller must verify and lock the local App owner.
 * No email, Meta token or raw Facebook identifier is persisted.
 */
final readonly class FacebookIdentityStore
{
    private const TABLE = 'symsvel_facebook_login_identities';

    public function __construct(private Connection $db) {}

    public static function key(FacebookIdentity $identity): string
    {
        return self::scopedKey($identity->appId, $identity->subject);
    }

    /** Same app-scoped key for independently authenticated Meta callback envelopes. */
    public static function scopedKey(string $appId, string $subject): string
    {
        if (!preg_match('/^[0-9]{1,32}$/D', $appId) || !preg_match('/^[0-9]{1,64}$/D', $subject)) {
            throw new \InvalidArgumentException('Invalid Facebook identity scope.');
        }
        return hash('sha256', "facebook\0".$appId."\0".$subject);
    }

    public function owner(FacebookIdentity $identity, bool $lock = false): ?int
    {
        return $this->ownerByHash(self::key($identity), $lock);
    }

    public function ownerByHash(string $hash, bool $lock = false): ?int
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
            return null;
        }
        $sql = $this->lock('SELECT user_id FROM '.self::TABLE.' WHERE subject_hash = ?', $lock);
        $owner = $this->db->fetchOne($sql, [$hash]);
        return $owner === false ? null : (int) $owner;
    }

    /** Exact current association epoch, under the existing owner transaction. */
    public function association(string $hash, bool $lock = false): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $hash)) return null;
        $row = $this->db->fetchAssociative($this->lock('SELECT user_id, linked_at FROM '.self::TABLE.' WHERE subject_hash = ?', $lock), [$hash]);
        return $row === false ? null : ['user_id' => (int) $row['user_id'], 'linked_at' => (int) $row['linked_at']];
    }

    public function hasIdentity(int $userId, bool $lock = false): bool
    {
        if ($userId < 1) {
            return false;
        }
        $sql = $this->lock('SELECT user_id FROM '.self::TABLE.' WHERE user_id = ?', $lock);
        return $this->db->fetchOne($sql, [$userId]) !== false;
    }

    private function lock(string $sql, bool $lock): string
    {
        if ($lock && !$this->db->isTransactionActive()) {
            throw new \LogicException('Facebook identity lock requires an owner transaction.');
        }
        // SQLite callers must acquire the corresponding owner write lock using the native contract.
        if ($lock && !$this->db->getDatabasePlatform() instanceof SQLitePlatform) {
            $sql .= ' FOR UPDATE';
        }
        return $sql;
    }

    /** Caller holds the confirmed App owner lock. Let uniqueness failures roll back the transaction. */
    public function attach(FacebookIdentity $identity, int $userId, \DateTimeImmutable $now): void
    {
        $this->requireOwnerTransaction($userId);
        $this->db->insert(self::TABLE, [
            'subject_hash' => self::key($identity),
            'user_id' => $userId,
            'linked_at' => $now->getTimestamp(),
        ]);
    }

    /**
     * Exact association removal; NOT an authorization or last-login-method check.
     * The caller must establish those safeguards and revoke pending grants/sessions atomically.
     */
    public function detach(string $expectedHash, int $userId): bool
    {
        $this->requireOwnerTransaction($userId);
        if (preg_match('/^[a-f0-9]{64}$/D', $expectedHash) !== 1) {
            return false;
        }
        return $this->db->delete(self::TABLE, [
            'subject_hash' => $expectedHash,
            'user_id' => $userId,
        ]) === 1;
    }

    private function requireOwnerTransaction(int $userId): void
    {
        if ($userId < 1 || !$this->db->isTransactionActive()) {
            throw new \LogicException('Facebook identity mutation requires an owner transaction.');
        }
    }
}
