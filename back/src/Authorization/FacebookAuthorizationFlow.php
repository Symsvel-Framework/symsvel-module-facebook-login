<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Authorization;

use SymSvel\Module\FacebookLogin\OAuth\FacebookConfiguration;
use SymSvel\Module\FacebookLogin\OAuth\FacebookIdentity;
use SymSvel\Module\FacebookLogin\OAuth\FacebookOAuthClient;

/** Internal only. The future HTTP adapter must enforce trusted App origin and current Settings. */
final readonly class FacebookAuthorizationFlow
{
    public function __construct(private FacebookAttemptStore $attempts, private FacebookOAuthClient $client) {}

    public function start(FacebookConfiguration $configuration, string $revision, #[\SensitiveParameter] string $proof, string $clientIp, \DateTimeImmutable $now, string $mode = 'login', ?int $userId = null): ?string
    {
        return $this->attempts->start($proof, $configuration->fingerprint($revision), $clientIp, $now, $mode, $userId)?->url($configuration);
    }

    public function complete(FacebookConfiguration $configuration, string $revision, #[\SensitiveParameter] string $state, #[\SensitiveParameter] string $proof, #[\SensitiveParameter] string $code, \DateTimeImmutable $now, string $mode = 'login', ?int $userId = null): ?FacebookIdentity
    {
        if (!$this->attempts->consume($state, $proof, $configuration->fingerprint($revision), $now, $mode, $userId)) {
            return null;
        }
        // Even an empty/invalid code or a remote error spends the authorization.
        return $this->client->exchange($code, $configuration, $now);
    }
}
