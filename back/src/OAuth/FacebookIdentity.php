<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\OAuth;

/** App-scoped identity; email is only a hint, not proof of mailbox ownership. */
final readonly class FacebookIdentity
{
    private function __construct(
        public string $appId,
        public string $subject,
        public ?string $email,
    ) {}

    public static function fromInspectedProfile(string $appId, string $subject, array $profile, bool $emailGranted): ?self
    {
        if (!preg_match('/^[0-9]{1,32}$/D', $appId)
            || !preg_match('/^[0-9]{1,64}$/D', $subject)
            || ($profile['id'] ?? null) !== $subject) {
            return null;
        }
        $raw = $profile['email'] ?? null;
        $email = $emailGranted && is_string($raw) ? strtolower(trim($raw)) : null;
        if ($email === null || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $email = null;
        }
        return new self($appId, $subject, $email);
    }
}
