<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymSvel\Module\FacebookLogin\Callback\FacebookCallbackReceipts;
use SymSvel\Module\FacebookLogin\Callback\FacebookNotificationProcessor;
use SymSvel\Module\FacebookLogin\Callback\FacebookReceiptOrigin;

final readonly class FacebookNotificationController
{
    public function __construct(
        private FacebookNotificationProcessor $notifications,
        private FacebookCallbackReceipts $receipts,
        private FacebookReceiptOrigin $origin,
        private TranslatorInterface $translator,
    ) {}

    #[Route('/apiopen/facebook-login/deauthorize', name: 'symsvel_facebook_deauthorize', methods: ['POST'], format: 'json')]
    public function deauthorize(Request $request): JsonResponse
    {
        return $this->notify($request, false);
    }

    #[Route('/apiopen/facebook-login/data-deletion', name: 'symsvel_facebook_data_deletion', methods: ['POST'], format: 'json')]
    public function deletion(Request $request): JsonResponse
    {
        return $this->notify($request, true);
    }

    private function notify(Request $request, bool $deletion): JsonResponse
    {
        $origin = $this->origin->current();
        if (!$request->isSecure() || $origin === null) {
            return self::json(['error' => ['code' => 'unavailable']], 503);
        }
        // The server-to-server callback authenticates by signature, not an App
        // bearer, Origin header, cookie, or a client-supplied redirect URL.
        $type = strtolower(trim(explode(';', $request->headers->get('Content-Type', ''), 2)[0]));
        $raw = $request->getContent();
        if ($type !== 'application/x-www-form-urlencoded' || strlen($raw) > 8210
            || $request->query->count() !== 0
            || !preg_match('/^signed_request=([A-Za-z0-9_-]+\.[A-Za-z0-9_-]+)$/D', $raw, $match)
            || strlen($match[1]) > 8192) {
            return self::json(['error' => ['code' => 'invalid_request']], 400);
        }
        $code = $this->notifications->process($match[1], self::now());
        if ($code === null) {
            // A rejected signature or retryable conflict never receives a successful receipt.
            return self::json(['error' => ['code' => 'unavailable']], 409);
        }
        return self::json($deletion ? [
            'url' => $origin.'/apiopen/facebook-login/deletion-status?code='.$code,
            'confirmation_code' => $code,
        ] : ['status' => 'completed']);
    }

    #[Route('/apiopen/facebook-login/deletion-status', name: 'symsvel_facebook_deletion_status', methods: ['GET'], format: 'html')]
    public function status(Request $request): Response
    {
        $locale = $request->getPreferredLanguage(['en', 'fr']) ?? 'en';
        $query = $request->query->all();
        $code = $query['code'] ?? null;
        $available = $request->isSecure() && $this->origin->current() !== null;
        $complete = $available && count($query) === 1 && is_string($code) && $this->receipts->isComplete($code, self::now());
        $title = $this->translator->trans('receipt.title', [], 'facebook_login', $locale);
        $body = $this->translator->trans($complete ? 'receipt.completed' : 'receipt.unavailable', [], 'facebook_login', $locale);
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        // No external resources, scripts, links, identifier or code echoed into the document.
        $html = '<!doctype html><html lang="'.$escape($locale).'"><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="referrer" content="no-referrer">'
            .'<title>'.$escape($title).'</title></head><body><main><h1>'.$escape($title).'</h1><p>'.$escape($body).'</p></main></body></html>';
        $response = new Response($html, $available ? ($complete ? 200 : 404) : 503, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Language' => $locale,
            'Content-Security-Policy' => "default-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        ]);
        return self::protect($response);
    }

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    private static function json(array $body, int $status = 200): JsonResponse
    {
        $response = new JsonResponse($body, $status);
        self::protect($response);
        return $response;
    }

    private static function protect(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        return $response;
    }
}
