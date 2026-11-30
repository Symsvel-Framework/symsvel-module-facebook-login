<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Settings;

use SymSvel\Module\FacebookLogin\OAuth\FacebookConfiguration;

/** A persisted Settings revision, not a browser-provided version or a hash of current values. */
final readonly class FacebookLoginSnapshot
{
    private function __construct(public FacebookConfiguration $configuration, private string $revision) {}

    public static function fromSettings(#[\SensitiveParameter] array $values, string $origin, string $revision, bool $requireEnabled = true): ?self
    {
        if (($requireEnabled && ($values['facebook-login.enabled'] ?? null) !== '1')
            || !preg_match('/^[a-f0-9]{64}$/D', $revision)) {
            return null;
        }
        $appId = $values['facebook-login.app_id'] ?? null;
        $secret = $values['facebook-login.app_secret'] ?? null;
        if (!is_string($appId) || !is_string($secret)) {
            return null;
        }
        try {
            return new self(new FacebookConfiguration($appId, $secret, $origin), $revision);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    public function fingerprint(): string
    {
        return $this->configuration->fingerprint($this->revision);
    }

    /** Internal use by the authorization flow, never serialized to the browser. */
    public function revision(): string
    {
        return $this->revision;
    }
}
