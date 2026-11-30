<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Callback;

/**
 * Authenticated Meta envelope, NOT proof of the event type or permission to erase a local account.
 * The caller must enforce event context, replay handling and applicable data policy.
 */
final readonly class FacebookSignedRequest
{
    private function __construct(
        public string $appId,
        public string $subject,
        public int $issuedAt,
        public string $fingerprint,
    ) {}

    /**
     * The caller supplies an explicit freshness policy. Retries and delayed deletion requests
     * require a policy decided before exposing the callback; no implicit acceptance of old events.
     */
    public static function verify(
        #[\SensitiveParameter] string $request,
        string $appId,
        #[\SensitiveParameter] string $secret,
        \DateTimeImmutable $now,
        int $maxAgeSeconds,
    ): ?self {
        if ($maxAgeSeconds < 1 || $maxAgeSeconds > 86400
            || !preg_match('/^[0-9]{1,32}$/D', $appId)
            || !preg_match('/^[a-fA-F0-9]{32}$/D', $secret)) {
            throw new \InvalidArgumentException('Invalid signed request verification policy.');
        }
        if (strlen($request) > 8192 || substr_count($request, '.') !== 1) {
            return null;
        }
        [$encodedSignature, $encodedPayload] = explode('.', $request, 2);
        $signature = self::decode($encodedSignature);
        if ($signature === null || strlen($signature) !== 32
            || !hash_equals(hash_hmac('sha256', $encodedPayload, $secret, true), $signature)) {
            return null;
        }
        $payload = self::decode($encodedPayload);
        if ($payload === null) {
            return null;
        }
        try {
            $data = json_decode($payload, true, 16, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($data) || ($data['algorithm'] ?? null) !== 'HMAC-SHA256') {
            return null;
        }
        $subject = $data['user_id'] ?? null;
        $issuedAt = $data['issued_at'] ?? null;
        $stamp = $now->getTimestamp();
        if (!is_string($subject) || !preg_match('/^[0-9]{1,64}$/D', $subject)
            || !is_int($issuedAt) || $issuedAt < 1 || $issuedAt > $stamp + 60
            || $issuedAt < $stamp - $maxAgeSeconds
            || (array_key_exists('app_id', $data) && $data['app_id'] !== $appId)
            || array_key_exists('oauth_token', $data) || array_key_exists('code', $data)
            || array_key_exists('page', $data)) {
            return null;
        }
        // Retain only the required identity, timestamp and an app-scoped envelope digest.
        // The raw signed request and signature are never returned.
        return new self($appId, $subject, $issuedAt, hash('sha256', $appId."\0".$request));
    }

    /** Reject non-canonical encodings, padding, whitespace and non-zero unused bits. */
    private static function decode(#[\SensitiveParameter] string $value): ?string
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/D', $value) || strlen($value) % 4 === 1) {
            return null;
        }
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        if ($decoded === false || rtrim(strtr(base64_encode($decoded), '+/', '-_'), '=') !== $value) {
            return null;
        }
        return $decoded;
    }
}
