<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use SymSvel\Module\FacebookLogin\OAuth\FacebookAuthorization;
use SymSvel\Module\FacebookLogin\OAuth\FacebookConfiguration;
use SymSvel\Module\FacebookLogin\OAuth\FacebookOAuthClient;

final class FacebookOAuthTest extends TestCase
{
    private function configuration(): FacebookConfiguration
    {
        return new FacebookConfiguration('123', str_repeat('a', 32), 'https://app.example.test');
    }

    public function testAuthorizationUsesCodeAndIndependentRandomStates(): void
    {
        $a = FacebookAuthorization::generate();
        self::assertNotSame($a->state, FacebookAuthorization::generate()->state);
        $url = $a->url($this->configuration());
        self::assertStringStartsWith('https://www.facebook.com/v27.0/dialog/oauth?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);
        self::assertSame([
            'client_id' => '123', 'redirect_uri' => 'https://app.example.test/facebook-login/callback',
            'response_type' => 'code', 'scope' => 'public_profile,email', 'state' => $a->state,
        ], $params);
    }

    #[DataProvider('invalidOrigins')]
    public function testRejectsUntrustedOrigin(string $origin): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new FacebookConfiguration('123', str_repeat('a', 32), $origin);
    }

    public static function invalidOrigins(): iterable
    {
        foreach (['http://app.example.test', 'https://app.example.test/path', 'https://app.example.test?x=1', 'https://app.example.test@evil.test', 'https://app.example.test:99999'] as $origin) {
            yield [$origin];
        }
    }

    private function metadata(array $overrides = []): array
    {
        return array_replace(['app_id' => '123', 'type' => 'USER', 'is_valid' => true,
            'user_id' => '456', 'expires_at' => 2000, 'data_access_expires_at' => 3000,
            'scopes' => ['public_profile', 'email']], $overrides);
    }

    private function exchange(array $data, array $profile, ?array $token = null): ?\SymSvel\Module\FacebookLogin\OAuth\FacebookIdentity
    {
        $responses = [
            new MockResponse(json_encode($token ?? ['access_token' => 'example-token', 'token_type' => 'bearer'], JSON_THROW_ON_ERROR)),
            new MockResponse(json_encode(['data' => $data], JSON_THROW_ON_ERROR)),
            new MockResponse(json_encode($profile, JSON_THROW_ON_ERROR)),
        ];
        $http = new MockHttpClient($responses);
        return (new FacebookOAuthClient($http))->exchange('example-code', $this->configuration(), new \DateTimeImmutable('@1000'));
    }

    public function testVerifiedAppScopedIdentityAndOptionalEmail(): void
    {
        $identity = $this->exchange($this->metadata(), ['id' => '456', 'email' => 'Test@Example.org']);
        self::assertNotNull($identity);
        self::assertSame('123', $identity->appId);
        self::assertSame('456', $identity->subject);
        self::assertSame('test@example.org', $identity->email);
        $noEmail = $this->exchange($this->metadata(['scopes' => ['public_profile']]), ['id' => '456', 'email' => 'ignored@example.org']);
        self::assertNotNull($noEmail);
        self::assertNull($noEmail->email);
        self::assertNull($this->exchange($this->metadata(), ['id' => '456'])?->email);
    }

    #[DataProvider('invalidMetadata')]
    public function testRejectsInvalidTokenMetadata(array $overrides): void
    {
        self::assertNull($this->exchange($this->metadata($overrides), ['id' => '456']));
    }

    public static function invalidMetadata(): iterable
    {
        yield 'invalid' => [['is_valid' => false]];
        yield 'wrong app' => [['app_id' => '999']];
        yield 'page token' => [['type' => 'PAGE']];
        yield 'expired' => [['expires_at' => 1000]];
        yield 'expired access' => [['data_access_expires_at' => 1000]];
        yield 'missing profile scope' => [['scopes' => ['email']]];
        yield 'invalid subject' => [['user_id' => null]];
        yield 'malformed validity' => [['is_valid' => 'true']];
    }

    public function testRejectsMismatchedProfileAndMissingToken(): void
    {
        self::assertNull($this->exchange($this->metadata(), ['id' => '999']));
        self::assertNull($this->exchange($this->metadata(), ['id' => '456'], ['token_type' => 'bearer']));
    }

    public function testTransportFailureAndRedirectFailClosed(): void
    {
        foreach ([new MockResponse('broken json'), new MockResponse('', ['http_code' => 302])] as $response) {
            $http = new MockHttpClient($response);
            self::assertNull((new FacebookOAuthClient($http))->exchange('example-code', $this->configuration(), new \DateTimeImmutable('@1000')));
        }
    }

    public function testStandaloneFactoryDoesNotUseTraceableClient(): void
    {
        $client = FacebookOAuthClient::create();
        $transport = (new \ReflectionProperty(FacebookOAuthClient::class, 'http'))->getValue($client);
        self::assertInstanceOf(\Symfony\Contracts\HttpClient\HttpClientInterface::class, $transport);
        self::assertNotInstanceOf(\Symfony\Component\HttpClient\TraceableHttpClient::class, $transport);
    }

    public function testMalformedOrOversizedResponsesNeverProceedToInspection(): void
    {
        foreach (['null', 'true', '"token"', '{"access_token":"'.str_repeat('a', 66000).'"}',
            '{"error":{"message":"sensitive"},"access_token":"example-token","token_type":"bearer"}'] as $body) {
            $calls = 0;
            $http = new MockHttpClient(static function () use (&$calls, $body): MockResponse {
                ++$calls;
                return new MockResponse($body);
            });
            self::assertNull((new FacebookOAuthClient($http))->exchange('example-code', $this->configuration(), new \DateTimeImmutable('@1000')));
            self::assertSame(1, $calls);
        }
    }

    public function testResponseProgressGuardRejectsOversizedDownload(): void
    {
        $http = new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
            ($options['on_progress'])(65537, 0);
            return new MockResponse('{}');
        });
        self::assertNull((new FacebookOAuthClient($http))->exchange('example-code', $this->configuration(), new \DateTimeImmutable('@1000')));
    }

    public function testRequestsUseFixedHostsNoRedirectAndAppSecretProof(): void
    {
        $requests = [];
        $responses = [
            ['access_token' => 'example-token', 'token_type' => 'bearer'],
            ['data' => $this->metadata()],
            ['id' => '456'],
        ];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests, &$responses): MockResponse {
            $requests[] = [$method, $url, $options['max_redirects']];
            return new MockResponse(json_encode(array_shift($responses), JSON_THROW_ON_ERROR));
        });
        self::assertNotNull((new FacebookOAuthClient($http))->exchange('example-code', $this->configuration(), new \DateTimeImmutable('@1000')));
        self::assertCount(3, $requests);
        foreach ($requests as [$method, $url, $redirects]) {
            self::assertSame('GET', $method);
            self::assertStringStartsWith('https://graph.facebook.com/v27.0/', $url);
            self::assertSame(0, $redirects);
        }
        parse_str((string) parse_url($requests[2][1], PHP_URL_QUERY), $query);
        self::assertSame(hash_hmac('sha256', 'example-token', str_repeat('a', 32)), $query['appsecret_proof']);
        self::assertSame('id,email', $query['fields']);
    }
}
