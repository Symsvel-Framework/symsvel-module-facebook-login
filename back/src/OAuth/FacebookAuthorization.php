<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\OAuth;

final readonly class FacebookAuthorization
{
    public function __construct(public string $state)
    {
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/D', $state)) {
            throw new \InvalidArgumentException('Invalid Facebook authorization state.');
        }
    }

    public static function generate(): self
    {
        return new self(rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='));
    }

    public function url(FacebookConfiguration $configuration): string
    {
        return 'https://www.facebook.com/'.FacebookConfiguration::GRAPH_VERSION.'/dialog/oauth?'.http_build_query([
            'client_id' => $configuration->appId,
            'redirect_uri' => $configuration->redirectUri,
            'response_type' => 'code',
            'scope' => 'public_profile,email',
            'state' => $this->state,
        ], '', '&', PHP_QUERY_RFC3986);
    }
}
