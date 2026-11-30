<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Identity;

use Doctrine\DBAL\Connection;
use SymSvel\Module\Auth\Identity\ExternalAppGrant;
use SymSvel\Module\Auth\Identity\ExternalAppIdentityProvider;
use SymSvel\Module\Auth\Identity\TransactionalPrincipalStatus;
use SymSvel\Module\Auth\Token\TokenSubject;
use Symfony\Component\Clock\ClockInterface;
use SymSvel\Module\FacebookLogin\Authorization\FacebookAttemptStore;
use SymSvel\Module\FacebookLogin\Authorization\FacebookAuthorizationFlow;
use SymSvel\Module\FacebookLogin\Settings\FacebookLoginSettings;

/** Existing, explicitly linked App accounts only. Never creates users or trusts a Meta email. */
final readonly class FacebookExternalProvider implements ExternalAppIdentityProvider
{
    public function __construct(
        private Connection $db,
        private TransactionalPrincipalStatus $status,
        private FacebookLoginSettings $settings,
        private FacebookAuthorizationFlow $flow,
        private FacebookAttemptStore $attempts,
        private FacebookIdentityStore $identities,
        private ClockInterface $clock,
    ) {}

    public function providerId(): string
    {
        return 'facebook';
    }

    public function redeem(#[\SensitiveParameter] string $code, #[\SensitiveParameter] string $state, #[\SensitiveParameter] string $browserProof, \DateTimeImmutable $now): ?ExternalAppGrant
    {
        if ($this->db->isTransactionActive()) {
            throw new \LogicException('Facebook redemption owns its transaction.');
        }
        $snapshot = $this->settings->current();
        if ($snapshot === null) {
            return null;
        }
        $now = max($now, $this->clock->now());
        $identity = $this->flow->complete($snapshot->configuration, $snapshot->revision(), $state, $browserProof, $code, $now);
        if ($identity === null) {
            return null;
        }
        $hash = FacebookIdentityStore::key($identity);
        $fingerprint = $snapshot->fingerprint();
        try {
            return $this->db->transactional(function () use ($hash, $fingerprint, $state, $browserProof, $now): ?ExternalAppGrant {
                $owner = $this->identities->ownerByHash($hash);
                if ($owner === null) {
                    return null;
                }
                $subject = new TokenSubject('app', $owner);
                if (!$this->status->lockActive($subject)) {
                    return null;
                }
                $current = $this->settings->current(true);
                if ($current === null || !hash_equals($fingerprint, $current->fingerprint())) {
                    return null;
                }
                $association = $this->identities->association($hash, true);
                if ($association === null || $association['user_id'] !== $owner) {
                    return null;
                }
                $now = max($now, $this->clock->now());
                $reference = $this->attempts->bindGrant($state, $browserProof, $fingerprint, $owner, $hash, $now, $association['linked_at']);
                return $reference === null ? null : new ExternalAppGrant('facebook', $subject, $reference);
            });
        } catch (\DomainException) {
            return null;
        }
    }

    /** Auth already holds the active owner lock. No network and no session issuance here. */
    public function allows(TokenSubject $subject, string $reference, \DateTimeImmutable $now): bool
    {
        if ($subject->context !== 'app' || !$this->db->isTransactionActive()) {
            return false;
        }
        $snapshot = $this->settings->current(true);
        if ($snapshot === null) {
            return false;
        }
        $now = max($now, $this->clock->now());
        $hash = $this->attempts->grantIdentity($reference, $subject->id, $snapshot->fingerprint(), $now);
        if ($hash === null || $this->identities->ownerByHash($hash, true) !== $subject->id) return false;
        // The grant and identity are locked. Check expiry again before Auth emits a session.
        return $this->attempts->grantIdentity($reference, $subject->id, $snapshot->fingerprint(),
            max($now, $this->clock->now())) === $hash;
    }
}
