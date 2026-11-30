<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Callback;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use SymSvel\Module\Auth\Token\DbalTokenStore;
use SymSvel\Module\Auth\Token\TokenSubject;
use Symfony\Component\Clock\ClockInterface;
use SymSvel\Module\FacebookLogin\Authorization\FacebookAttemptStore;
use SymSvel\Module\FacebookLogin\Identity\FacebookIdentityStore;
use SymSvel\Module\FacebookLogin\Settings\FacebookLoginSettings;
use SymSvel\Module\Users\Service\InactiveUsers;

/** Internal only: Meta notification kinds share provider-only erasure semantics. */
final readonly class FacebookNotificationProcessor
{
    public function __construct(
        private Connection $db,
        private DbalTokenStore $tokens,
        private InactiveUsers $owners,
        private FacebookLoginSettings $settings,
        private FacebookIdentityStore $identities,
        private FacebookAttemptStore $attempts,
        private FacebookCallbackReceipts $receipts,
        private FacebookRevocationFence $fences,
        private ClockInterface $clock,
    ) {}

    /** A null result is not an acknowledgment. Caller must allow a retry or manual treatment. */
    public function process(#[\SensitiveParameter] string $signedRequest, \DateTimeImmutable $now): ?string
    {
        if ($this->db->isTransactionActive() || !$this->db->isAutoCommit()) {
            throw new \LogicException('Notification owns its transaction.');
        }
        $snapshot = $this->settings->notification();
        if ($snapshot === null) return null;
        $now = max($now, $this->clock->now());
        $event = FacebookSignedRequest::verify($signedRequest, $snapshot->configuration->appId, $snapshot->configuration->secret(), $now, 86400);
        if ($event === null) return null;
        $hash = FacebookIdentityStore::scopedKey($event->appId, $event->subject);
        $expected = $this->identities->ownerByHash($hash);
        $fingerprint = $snapshot->fingerprint();
        try {
            return $this->tokens->transaction(function () use ($event, $hash, $expected, $fingerprint, $now): ?string {
                $mutate = function () use ($event, $hash, $expected, $fingerprint, $now): ?string {
                    $current = $this->settings->notification(true);
                    if ($current === null || !hash_equals($fingerprint, $current->fingerprint())) return null;
                    $now = max($now, $this->clock->now());
                    if ($event->issuedAt < $now->getTimestamp() - 86400) return null;
                    // Shared across notification kinds, including after rotation: never execute an old envelope twice.
                    if ($this->receipts->hasEvent($event)) {
                        $now = max($now, $this->clock->now());
                        if ($event->issuedAt < $now->getTimestamp() - 86400) return null;
                        return $this->receipts->existing($event, $now);
                    }
                    $association = $this->identities->association($hash, true);
                    if ($association !== null && $association['user_id'] !== $expected) {
                        // A different owner appeared while the locks were acquired; retry from the beginning.
                        return null;
                    }
                    $now = max($now, $this->clock->now());
                    if ($event->issuedAt < $now->getTimestamp() - 86400) return null;
                    if ($association !== null && $association['linked_at'] <= $event->issuedAt) {
                        if (!$this->identities->detach($hash, $association['user_id'])) {
                            throw new \DomainException('Association changed concurrently.');
                        }
                        $this->attempts->eraseOwner($association['user_id']);
                        $this->tokens->revokeSubject(new TokenSubject('app', $association['user_id']), $now);
                    }
                    // Do not disrupt a newer completed association. Otherwise prevent resurrection by a pending link.
                    if ($association === null || $association['linked_at'] <= $event->issuedAt) {
                        $this->fences->mark($hash, $now);
                    }
                    $this->fences->cleanup($now);
                    $this->receipts->cleanup($now);
                    return $this->receipts->record($event, $now);
                };
                if ($expected === null) return $mutate();
                // Native Users inspection takes the owner row lock even when the account is disabled.
                // The nested DBAL savepoint does not release the outer transaction's owner lock.
                $result = null;
                $this->owners->inspect($expected, true, function (?array $row) use (&$result, $mutate): void {
                    // The owner data is intentionally not consumed, copied or logged.
                    $result = $mutate();
                });
                return $result;
            });
        } catch (UniqueConstraintViolationException|\DomainException) {
            // No partial effects survive; the sender may safely retry.
            return null;
        }
    }
}
