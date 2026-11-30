<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\OAuth;

final readonly class FacebookConfiguration
{
    public const GRAPH_VERSION = 'v27.0';

    public string $redirectUri;

    /** The App origin must come from trusted Setup configuration, never a browser request. */
    public function __construct(
        public string $appId,
        #[\SensitiveParameter] private string $appSecret,
        string $appOrigin,
    ) {
        if (!preg_match('/^[0-9]{1,32}$/D', $appId)
            || !preg_match('/^[a-fA-F0-9]{32}$/D', $appSecret)
            || !preg_match('~^https://(?:[a-z0-9.-]+|\[::1\])(?::[0-9]{1,5})?$~D', $appOrigin)) {
            throw new \InvalidArgumentException('Invalid Facebook configuration.');
        }
        $parts = parse_url($appOrigin);
        if ($parts === false || !isset($parts['host']) || (isset($parts['port']) && $parts['port'] < 1)
            || !filter_var($appOrigin, FILTER_VALIDATE_URL)) {
            throw new \InvalidArgumentException('Invalid Facebook origin.');
        }
        $this->redirectUri = $appOrigin.'/facebook-login/callback';
    }

    public function secret(): string
    {
        return $this->appSecret;
    }

    public function __debugInfo(): array
    {
        return ['appId' => $this->appId, 'redirectUri' => $this->redirectUri];
    }
}
