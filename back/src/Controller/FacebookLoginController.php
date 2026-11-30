<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use SymSvel\Module\Auth\Browser\TrustedAppOrigin;
use SymSvel\Module\FacebookLogin\Authorization\FacebookAuthorizationFlow;
use SymSvel\Module\FacebookLogin\Settings\FacebookLoginSettings;

/** Starts only a login attempt. Auth owns completion and the browser session. */
final readonly class FacebookLoginController
{
    public function __construct(
        private TrustedAppOrigin $origin,
        private FacebookLoginSettings $settings,
        private FacebookAuthorizationFlow $flow,
    ) {}

    #[Route('/apiopen/facebook-login/status', name: 'symsvel_facebook_login_status', methods: ['POST'], format: 'json')]
    public function status(Request $request): JsonResponse
    {
        if (!$this->origin->accepts($request)) return self::reply(['error' => ['code' => 'forbidden']], 403);
        return self::reply(['enabled' => $this->settings->current() !== null]);
    }

    #[Route('/apiopen/facebook-login/start', name: 'symsvel_facebook_login_start', methods: ['POST'], format: 'json')]
    public function start(Request $request): JsonResponse
    {
        if (!$this->origin->accepts($request)) return self::reply(['error' => ['code' => 'forbidden']], 403);
        if (strtolower(trim(explode(';', $request->headers->get('Content-Type', ''), 2)[0])) !== 'application/json'
            || strlen($request->getContent()) > 1024) return self::reply(['error' => ['code' => 'invalid_request']], 400);
        try { $body = json_decode($request->getContent(), true, 4, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { return self::reply(['error' => ['code' => 'invalid_request']], 400); }
        if (!is_array($body) || array_keys($body) !== ['browser_proof']
            || !is_string($body['browser_proof']) || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $body['browser_proof'])) {
            return self::reply(['error' => ['code' => 'invalid_request']], 400);
        }
        $config = $this->settings->current();
        if ($config === null) return self::reply(['error' => ['code' => 'unavailable']], 409);
        $url = $this->flow->start($config->configuration, $config->revision(), $body['browser_proof'],
            (string) $request->getClientIp(), new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        if ($url === null) return self::reply(['error' => ['code' => 'unavailable']], 429);
        return self::reply(['authorization_url' => $url]);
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
