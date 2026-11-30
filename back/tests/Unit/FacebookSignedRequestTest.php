<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\FacebookLogin\Callback\FacebookSignedRequest;

final class FacebookSignedRequestTest extends TestCase
{
    private const SECRET = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function sign(string $json, string $secret = self::SECRET): string
    {
        $payload = self::encode($json);
        return self::encode(hash_hmac('sha256', $payload, $secret, true)).'.'.$payload;
    }

    private static function payload(array $overrides = []): string
    {
        return json_encode(array_replace([
            'algorithm' => 'HMAC-SHA256', 'issued_at' => 1900, 'expires' => 2100,
            'user_id' => '12345678901234567890',
        ], $overrides), JSON_THROW_ON_ERROR);
    }

    private function verify(string $request, string $secret = self::SECRET, string $appId = '123'): ?FacebookSignedRequest
    {
        return FacebookSignedRequest::verify($request, $appId, $secret, new \DateTimeImmutable('@2000'), 300);
    }

    public function testOfficialShapeProducesOnlyScopedIdentityAndDigest(): void
    {
        $request = self::sign(self::payload());
        $verified = $this->verify($request);
        self::assertNotNull($verified);
        self::assertSame('123', $verified->appId);
        self::assertSame('12345678901234567890', $verified->subject);
        self::assertSame(1900, $verified->issuedAt);
        self::assertSame(hash('sha256', "123\0".$request), $verified->fingerprint);
        self::assertEquals($verified, $this->verify($request)); // Verification alone is not replay protection.
        self::assertNotSame($verified->fingerprint, $this->verify($request, self::SECRET, '456')?->fingerprint);
    }

    public function testTamperingAndOtherAppSecretAreRejected(): void
    {
        $request = self::sign(self::payload());
        [$signature] = explode('.', $request, 2);
        self::assertNull($this->verify($signature.'.'.self::encode(self::payload(['user_id' => '999']))));
        self::assertNull($this->verify($request, str_repeat('b', 32)));
        self::assertNull($this->verify(self::sign(self::payload(['app_id' => '456']))));
        self::assertNotNull($this->verify(self::sign(self::payload(['app_id' => '123']))));
    }

    #[DataProvider('invalidClaims')]
    public function testInvalidClaimsAreRejected(array $claims): void
    {
        self::assertNull($this->verify(self::sign(self::payload($claims))));
    }

    public static function invalidClaims(): iterable
    {
        yield 'algorithm substitution' => [['algorithm' => 'none']];
        yield 'missing algorithm' => [['algorithm' => null]];
        yield 'numeric user id' => [['user_id' => 123]];
        yield 'invalid user id' => [['user_id' => '12/3']];
        yield 'missing user id' => [['user_id' => null]];
        yield 'too old' => [['issued_at' => 1699]];
        yield 'future' => [['issued_at' => 2061]];
        yield 'wrong timestamp type' => [['issued_at' => '1900']];
        yield 'missing timestamp' => [['issued_at' => null]];
        yield 'login token' => [['oauth_token' => 'not-a-callback']];
        yield 'login code' => [['code' => 'not-a-callback']];
        yield 'page' => [['page' => ['id' => '123']]];
    }

    public function testMalformedEnvelopesAreRejected(): void
    {
        $valid = self::sign(self::payload());
        [$signature, $payload] = explode('.', $valid);
        foreach (['', '.', $valid.'.x', $signature.'=.' .$payload, $signature.'.'.$payload.'=',
            ' '.$valid, str_repeat('a', 8193), self::sign('not json'), self::sign('null'),
            self::sign('{"user_id":"123"}')] as $invalid) {
            self::assertNull($this->verify($invalid));
        }
        // A SHA-256 signature has two unused bits in its final base64url character.
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
        $last = strpos($alphabet, substr($signature, -1));
        $alias = substr($signature, 0, -1).$alphabet[$last + 1];
        self::assertNull($this->verify($alias.'.'.$payload));
    }

    public function testInvalidFreshnessPolicyThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        FacebookSignedRequest::verify(self::sign(self::payload()), '123', self::SECRET, new \DateTimeImmutable('@2000'), 0);
    }
}
