<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Callback;

/** Absolute receipt URLs are derived exclusively from the trusted Setup Back origin. */
final readonly class FacebookReceiptOrigin
{
    public function __construct(private ?string $explicitOrigin = null) {}

    public function current(): ?string
    {
        $origin = $this->explicitOrigin ?? ($_SERVER['SYMSVEL_BACK_ORIGIN'] ?? $_ENV['SYMSVEL_BACK_ORIGIN'] ?? getenv('SYMSVEL_BACK_ORIGIN'));
        if (!is_string($origin) || !preg_match('~^https://(?:[a-z0-9.-]+|\[::1\])(?::[0-9]{1,5})?$~D', $origin)
            || !filter_var($origin, FILTER_VALIDATE_URL)) return null;
        $parts = parse_url($origin);
        if ($parts === false || !isset($parts['host']) || (isset($parts['port']) && $parts['port'] < 1)) return null;
        return $origin;
    }
}
