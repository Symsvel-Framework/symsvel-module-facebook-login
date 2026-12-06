<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\OAuth;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Internal protocol primitive, never an HTTP endpoint. Use a dedicated unprofiled client. */
final readonly class FacebookOAuthClient
{
    private const MAX_RESPONSE_BYTES = 65536;

    /** Explicit injection for isolated tests; production uses create(). */
    public function __construct(private HttpClientInterface $http) {}

    /** Bypass the framework's shared, logged, retryable or traceable client. */
    public static function create(): self
    {
        return new self(HttpClient::create([
            'no_proxy' => '*',
            'verify_peer' => true,
            'verify_host' => true,
            'max_redirects' => 0,
        ]));
    }

    /** Caller MUST atomically consume a valid, browser-bound authorization before calling. */
    public function exchange(#[\SensitiveParameter] string $code, FacebookConfiguration $configuration, \DateTimeImmutable $now): ?FacebookIdentity
    {
        if ($code === '' || strlen($code) > 4096 || preg_match('/[\x00-\x20\x7f]/', $code)) {
            return null;
        }
        $secret = $configuration->secret();
        try {
            $token = $this->get('/oauth/access_token', [
                'client_id' => $configuration->appId,
                'client_secret' => $secret,
                'redirect_uri' => $configuration->redirectUri,
                'code' => $code,
            ]);
            $accessToken = $token['access_token'] ?? null;
            if (!is_string($accessToken) || $accessToken === '' || strlen($accessToken) > 16384
                || preg_match('/[\x00-\x20\x7f]/', $accessToken)
                || !is_string($token['token_type'] ?? null) || strtolower($token['token_type']) !== 'bearer') {
                return null;
            }
            $inspection = $this->get('/debug_token', ['input_token' => $accessToken], $configuration->appId.'|'.$secret);
            $data = $inspection['data'] ?? null;
            if (!is_array($data)) {
                return null;
            }
            $appId = $data['app_id'] ?? null;
            $subject = $data['user_id'] ?? null;
            $expires = $data['expires_at'] ?? null;
            $dataExpires = $data['data_access_expires_at'] ?? null;
            $scopes = $data['scopes'] ?? null;
            if (($data['is_valid'] ?? null) !== true || ($data['type'] ?? null) !== 'USER'
                || isset($data['error']) || (!is_string($appId) && !is_int($appId))
                || (string) $appId !== $configuration->appId
                || !is_string($subject) || !preg_match('/^[0-9]{1,64}$/D', $subject)
                || !is_int($expires) || $expires <= $now->getTimestamp()
                || (array_key_exists('data_access_expires_at', $data) && (!is_int($dataExpires) || $dataExpires <= $now->getTimestamp()))
                || !is_array($scopes) || !in_array('public_profile', $scopes, true)) {
                return null;
            }
            $emailGranted = in_array('email', $scopes, true);
            $profile = $this->get('/me', [
                'fields' => $emailGranted ? 'id,email' : 'id',
                'appsecret_proof' => hash_hmac('sha256', $accessToken, $secret),
            ], $accessToken);
            return FacebookIdentity::fromInspectedProfile($configuration->appId, $subject, $profile, $emailGranted);
        } catch (ExceptionInterface|\JsonException) {
            // Do not expose or log exception messages: Meta requests contain credentials.
            return null;
        }
    }

    private function get(string $path, #[\SensitiveParameter] array $query, #[\SensitiveParameter] ?string $bearer = null): array
    {
        $options = [
            'query' => $query,
            'max_redirects' => 0,
            'timeout' => 5,
            'max_duration' => 10,
            'extra' => ['trace_content' => false],
            'on_progress' => static function (int $downloaded, int $total): void {
                if ($downloaded > self::MAX_RESPONSE_BYTES || $total > self::MAX_RESPONSE_BYTES) {
                    throw new TransportException('Facebook response exceeds size limit.');
                }
            },
        ];
        if ($bearer !== null) {
            $options['auth_bearer'] = $bearer;
        }
        $response = $this->http->request('GET', 'https://graph.facebook.com/'.FacebookConfiguration::GRAPH_VERSION.$path, $options);
        if ($response->getStatusCode() !== 200) {
            $response->cancel();
            return [];
        }
        try {
            $raw = $response->getContent(false);
            if (strlen($raw) > self::MAX_RESPONSE_BYTES) {
                return [];
            }
            $body = json_decode($raw, true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            return is_array($body) && !array_key_exists('error', $body) ? $body : [];
        } finally {
            $response->cancel();
        }
    }
}
