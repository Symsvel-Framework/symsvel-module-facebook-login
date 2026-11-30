<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Identity;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use SymSvel\Module\Auth\Identity\AppCredentialConfirmation;
use SymSvel\Module\Auth\Identity\AuthenticatedTokenResolver;
use SymSvel\Module\Auth\Token\DbalTokenStore;
use SymSvel\Module\Auth\Token\TokenSubject;
use Symfony\Component\Clock\ClockInterface;
use SymSvel\Module\FacebookLogin\Authorization\FacebookAttemptStore;
use SymSvel\Module\FacebookLogin\Authorization\FacebookAuthorizationFlow;
use SymSvel\Module\FacebookLogin\Settings\FacebookLoginSettings;
use SymSvel\Module\FacebookLogin\Callback\FacebookRevocationFence;

/** Profile operations never issue an external or native session. */
final readonly class FacebookProfile
{
    public function __construct(
        private AuthenticatedTokenResolver $sessions,
        private AppCredentialConfirmation $confirmation,
        private DbalTokenStore $tokens,
        private FacebookLoginSettings $settings,
        private FacebookAttemptStore $attempts,
        private FacebookAuthorizationFlow $flow,
        private FacebookIdentityStore $identities,
        private FacebookSecurityContributor $erasure,
        private FacebookRevocationFence $fences,
        private ClockInterface $clock,
    ) {}

    public function status(#[\SensitiveParameter] string $access, \DateTimeImmutable $now): ?array
    {
        $subject = $this->sessions->resolve($access, 'app', $now);
        return $subject === null ? null : [
            'enabled' => $this->settings->current() !== null,
            'linked' => $this->identities->hasIdentity($subject->id),
        ];
    }

    public function start(#[\SensitiveParameter] string $access, #[\SensitiveParameter] string $proof, string $ip, \DateTimeImmutable $now): ?string
    {
        $subject = $this->sessions->resolve($access, 'app', $now);
        $config = $this->settings->current();
        if ($subject === null || $config === null || $this->identities->hasIdentity($subject->id)) return null;
        return $this->flow->start($config->configuration, $config->revision(), $proof, $ip, $now, 'link', $subject->id);
    }

    public function complete(
        #[\SensitiveParameter] string $access,
        #[\SensitiveParameter] string $code,
        #[\SensitiveParameter] string $state,
        #[\SensitiveParameter] string $proof,
        #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] ?string $factor,
        string $ip,
        \DateTimeImmutable $now,
    ): bool {
        if ($code === '' || strlen($code) > 4096 || $password === '' || strlen($password) > 4096
            || str_contains($password, "\0") || ($factor !== null && strlen($factor) > 32)) return false;
        $subject = $this->sessions->resolve($access, 'app', $now);
        $config = $this->settings->current();
        if ($subject === null || $config === null) return false;
        $fingerprint = $config->fingerprint();
        $now = max($now, $this->clock->now());
        $identity = $this->flow->complete($config->configuration, $config->revision(), $state, $proof, $code, $now, 'link', $subject->id);
        if ($identity === null) return false;
        $now = max($now, $this->clock->now());
        try {
            return $this->confirmation->execute($access, $password, $factor, $ip, $now,
                function (TokenSubject $confirmed) use ($subject, $fingerprint, $identity, $state, $proof, $now, $access): bool {
                    if ($confirmed != $subject) return false;
                    $current = $this->settings->current(true);
                    if ($current === null || !hash_equals($fingerprint, $current->fingerprint())) return false;
                    $hash = FacebookIdentityStore::key($identity);
                    if ($this->identities->owner($identity, true) !== null || $this->identities->hasIdentity($confirmed->id, true)) {
                        return false;
                    }
                    $now = max($now, $this->clock->now());
                    if ($this->sessions->resolve($access, 'app', $now) != $confirmed) return false;
                    $blockedBefore = $this->fences->blockedBefore($hash, $now);
                    $now = max($now, $this->clock->now());
                    if (!$this->attempts->finishLink($state, $proof, $fingerprint, $confirmed->id, $hash, $now, $blockedBefore)) return false;
                    $this->identities->attach($identity, $confirmed->id, $now);
                    return true;
                });
        } catch (UniqueConstraintViolationException|\DomainException) {
            return false;
        }
    }

    public function unlink(#[\SensitiveParameter] string $access, #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] ?string $factor, string $ip, \DateTimeImmutable $now): bool
    {
        $now = max($now, $this->clock->now());
        // Intentionally available even when Facebook Login has been disabled.
        // The local password must work, even when the provider has been disabled.
        return $this->confirmation->execute($access, $password, $factor, $ip, $now,
            function (TokenSubject $subject) use ($now, $access): bool {
                if (!$this->identities->hasIdentity($subject->id, true)) return false;
                $now = max($now, $this->clock->now());
                if ($this->sessions->resolve($access, 'app', $now) != $subject) return false;
                $this->erasure->eraseAppPrincipal($subject->id);
                // Auth already owns the outer transaction. Do not nest revokeWith().
                $this->tokens->revokeSubject($subject, $now);
                return true;
            });
    }
}
