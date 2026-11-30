<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use SymSvel\Module\Auth\Browser\TrustedAppOrigin;
use SymSvel\Module\FacebookLogin\Identity\FacebookProfile;

final readonly class FacebookProfileController
{
    public function __construct(private TrustedAppOrigin $origin, private FacebookProfile $profile) {}

    #[Route('/api/facebook-login/profile/status', name: 'symsvel_facebook_profile_status', methods: ['POST'], format: 'json')]
    public function status(Request $request): JsonResponse
    {
        if (!$this->origin->accepts($request)) return self::failure(403);
        $access = self::access($request);
        $status = $access === null ? null : $this->profile->status($access, self::now());
        return $status === null ? self::failure(401) : self::reply($status);
    }

    #[Route('/api/facebook-login/profile/start', name: 'symsvel_facebook_profile_start', methods: ['POST'], format: 'json')]
    public function start(Request $request): JsonResponse
    {
        if (!$this->origin->accepts($request)) return self::failure(403);
        if (($access = self::access($request)) === null) return self::failure(401);
        $body = self::body($request, ['browser_proof']);
        if ($body === null || !is_string($body['browser_proof']) || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $body['browser_proof'])) return self::failure(400);
        $url = $this->profile->start($access, $body['browser_proof'], (string) $request->getClientIp(), self::now());
        return $url === null ? self::failure(409) : self::reply(['authorization_url' => $url]);
    }

    #[Route('/api/facebook-login/profile/complete', name: 'symsvel_facebook_profile_complete', methods: ['POST'], format: 'json')]
    public function complete(Request $request): JsonResponse
    {
        if (!$this->origin->accepts($request)) return self::failure(403);
        if (($access = self::access($request)) === null) return self::failure(401);
        $body = self::body($request, ['code', 'state', 'browser_proof', 'password', 'factor_code']);
        if ($body === null || !self::credentials($body)
            || !is_string($body['code']) || $body['code'] === '' || strlen($body['code']) > 4096
            || !is_string($body['state']) || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $body['state'])
            || !is_string($body['browser_proof']) || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $body['browser_proof'])) return self::failure(400);
        $ok = $this->profile->complete($access, $body['code'], $body['state'], $body['browser_proof'],
            $body['password'], $body['factor_code'], (string) $request->getClientIp(), self::now());
        return $ok ? self::reply(['status' => 'linked']) : self::failure(409);
    }

    #[Route('/api/facebook-login/profile/unlink', name: 'symsvel_facebook_profile_unlink', methods: ['POST'], format: 'json')]
    public function unlink(Request $request): JsonResponse
    {
        if (!$this->origin->accepts($request)) return self::failure(403);
        if (($access = self::access($request)) === null) return self::failure(401);
        $body = self::body($request, ['password', 'factor_code']);
        if ($body === null || !self::credentials($body)) return self::failure(400);
        $ok = $this->profile->unlink($access, $body['password'], $body['factor_code'], (string) $request->getClientIp(), self::now());
        return $ok ? self::reply(['status' => 'unlinked', 'session_revoked' => true]) : self::failure(409);
    }

    private static function credentials(#[\SensitiveParameter] array $body): bool
    {
        return is_string($body['password']) && $body['password'] !== '' && strlen($body['password']) <= 4096
            && !str_contains($body['password'], "\0")
            && ($body['factor_code'] === null || (is_string($body['factor_code']) && strlen($body['factor_code']) <= 32));
    }

    private static function body(Request $request, array $keys): ?array
    {
        if (strtolower(trim(explode(';', $request->headers->get('Content-Type', ''), 2)[0])) !== 'application/json'
            || strlen($request->getContent()) > 16384) return null;
        try { $data = json_decode($request->getContent(), true, 4, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { return null; }
        if (!is_array($data) || array_is_list($data)) return null;
        $actual = array_keys($data);
        sort($actual); sort($keys);
        return $actual === $keys ? $data : null;
    }

    private static function access(Request $request): ?string
    {
        return preg_match('/^Bearer ([A-Za-z0-9_-]{43})$/D', $request->headers->get('Authorization', ''), $match) ? $match[1] : null;
    }

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    private static function failure(int $status): JsonResponse
    {
        return self::reply(['error' => ['code' => match ($status) {
            400 => 'invalid_request', 401 => 'unauthorized', 403 => 'forbidden', default => 'unavailable',
        }]], $status);
    }

    private static function reply(array $data, int $status = 200): JsonResponse
    {
        $response = new JsonResponse($data, $status);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        return $response;
    }
}
