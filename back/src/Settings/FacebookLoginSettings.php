<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Settings;

use SymSvel\Module\Settings\Service\SettingManager;

final readonly class FacebookLoginSettings
{
    private const KEYS = ['facebook-login.enabled', 'facebook-login.app_id', 'facebook-login.app_secret'];

    public function __construct(private SettingManager $settings, private ?string $explicitAppOrigin = null) {}

    /** $lock is permitted only inside the existing native owner transaction. */
    public function current(bool $lock = false): ?FacebookLoginSnapshot
    {
        return $this->snapshot($lock, true);
    }

    /** Notifications remain verifiable with configured credentials even when login is disabled. */
    public function notification(bool $lock = false): ?FacebookLoginSnapshot
    {
        return $this->snapshot($lock, false);
    }

    private function snapshot(bool $lock, bool $requireEnabled): ?FacebookLoginSnapshot
    {
        $origin = $this->explicitAppOrigin ?? ($_SERVER['SYMSVEL_APP_ORIGIN'] ?? $_ENV['SYMSVEL_APP_ORIGIN'] ?? getenv('SYMSVEL_APP_ORIGIN'));
        if (!is_string($origin)) {
            return null;
        }
        try {
            $snapshot = $this->settings->currentSnapshot(self::KEYS, $lock);
        } catch (\DomainException|\InvalidArgumentException) {
            // Missing or unsynchronized definitions/rows must not permit authentication.
            return null;
        }
        return FacebookLoginSnapshot::fromSettings($snapshot['values'], $origin, $snapshot['revision'], $requireEnabled);
    }
}
