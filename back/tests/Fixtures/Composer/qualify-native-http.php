<?php

declare(strict_types=1);

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use SymSvel\Tooling\Module\ModuleMigrationRegistry;

// Exercise the real kernel only against the disposable installed Back.
$root = realpath($argv[1] ?? '');
if ($root === false || !is_file($root.'/vendor/autoload.php') ||
    !is_link($root.'/vendor/symsvel-framework/module-facebook-login') ||
    realpath($root.'/vendor/symsvel-framework/module-facebook-login') !== realpath(dirname(__DIR__, 4)) ||
    getenv('APP_ENV') !== 'test' ||
    getenv('DATABASE_URL') !== 'sqlite:///'.$root.'/var/qualification.sqlite' ||
    !is_file($root.'/var/qualification.sqlite') ||
    getenv('SYMSVEL_APP_ORIGIN') !== 'https://app.qualification.test' ||
    getenv('SYMSVEL_BACK_ORIGIN') !== 'https://api.qualification.test') {
    throw new RuntimeException('An isolated migrated Back qualification database is required.');
}
require $root.'/vendor/autoload.php';
(new \Symfony\Component\Dotenv\Dotenv())->bootEnv($root.'/.env');
$kernel = new \App\Kernel('test', false);

function requireCondition(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function checkResponse(\App\Kernel $kernel, string $path, string $origin, string $body, int $status, array $expected): void
{
    $request = Request::create(
        'https://api.qualification.test'.$path,
        'POST',
        [],
        [],
        [],
        ['HTTP_ORIGIN' => $origin, 'CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '127.0.0.1'],
        $body,
    );
    $response = $kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, false);
    try {
        requireCondition($response->getStatusCode() === $status, $path.' unexpected HTTP status '.$response->getStatusCode());
        $payload = json_decode((string) $response->getContent(), true, 8, JSON_THROW_ON_ERROR);
        requireCondition($response->headers->get('X-SymSvel-Maintenance') === 'false', $path.' missing inactive maintenance header');
        requireCondition($payload === ['maintenance' => false] + $expected, $path.' unexpected JSON response: '.json_encode($payload, JSON_THROW_ON_ERROR));
        requireCondition($response->headers->hasCacheControlDirective('no-store'), $path.' missing no-store');
        requireCondition($response->headers->get('Referrer-Policy') === 'no-referrer', $path.' missing no-referrer');
    } finally {
        $kernel->terminate($request, $response);
    }
}

try {
    $kernel->boot();
    $db = $kernel->getContainer()->get('doctrine')->getConnection();
    $receipts = (new ModuleMigrationRegistry())->read(dirname($root));
    foreach (['20261130090000', '20261130090001', '20261130090002', '20261130090003', '20261130090004', '20261130090005', '20261130100002'] as $version) {
        requireCondition(isset($receipts['facebook-login/Version'.$version.'.php']), 'Missing native Facebook migration receipt '.$version);
    }
    requireCondition($db->createSchemaManager()->tablesExist(['symsvel_facebook_login_attempts', 'symsvel_facebook_login_identities', 'symsvel_facebook_login_receipts', 'symsvel_facebook_login_fences', 'symsvel_settings', 'symsvel_users']), 'Missing migrated native tables');
    $settings = $db->fetchAllKeyValue("SELECT setting_key, value FROM symsvel_settings WHERE setting_key LIKE 'facebook-login.%'");
    requireCondition(count($settings) === 3 && ($settings['facebook-login.enabled'] ?? null) === '0', 'Native settings did not initialize Facebook disabled');
    requireCondition(array_key_exists('facebook-login.app_secret', $settings) && $settings['facebook-login.app_secret'] === null, 'A new installation must not have an OAuth secret');

    foreach (['20261129103901', '20261129104001', '20261129112001', '20261130100001'] as $version) {
        requireCondition(isset($receipts['google-login/Version'.$version.'.php']), 'Missing native Google migration receipt '.$version);
    }
    $googleSettings = $db->fetchAllKeyValue("SELECT setting_key, value FROM symsvel_settings WHERE setting_key LIKE 'google-login.%'");
    requireCondition(count($googleSettings) === 4 && (in_array('--after-reinstall', $argv, true) || ($googleSettings['google-login.enabled'] ?? null) === '0'), 'Google must initialize independently disabled');
    $trusted = 'https://app.qualification.test';
    $foreign = 'https://other.qualification.test';
    $proof = json_encode(['browser_proof' => str_repeat('a', 43)], JSON_THROW_ON_ERROR);
    checkResponse($kernel, '/apiopen/facebook-login/status', $trusted, '{}', 200, ['enabled' => false]);
    if (!in_array('--after-reinstall', $argv, true)) {
        checkResponse($kernel, '/apiopen/google-login/status', $trusted, '{}', 200, ['enabled' => false]);
    }
    checkResponse($kernel, '/apiopen/facebook-login/status', $foreign, '{}', 403, ['error' => ['code' => 'forbidden']]);
    checkResponse($kernel, '/apiopen/facebook-login/start', $trusted, '{}', 400, ['error' => ['code' => 'invalid_request']]);
    checkResponse($kernel, '/apiopen/facebook-login/start', $trusted, $proof, 409, ['error' => ['code' => 'unavailable']]);
    checkResponse($kernel, '/apiopen/facebook-login/start', $foreign, $proof, 403, ['error' => ['code' => 'forbidden']]);
    foreach (['status', 'start', 'complete', 'unlink'] as $action) {
        checkResponse($kernel, '/api/facebook-login/profile/'.$action, $trusted, '{}', 401, ['error' => ['code' => 'unauthorized']]);
    }
    foreach (['deauthorize', 'data-deletion'] as $action) {
        $request = Request::create('https://api.qualification.test/apiopen/facebook-login/'.$action, 'POST', [], [], [],
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], 'signed_request=a.b');
        $response = $kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, false);
        try {
            requireCondition($response->getStatusCode() === 409, 'Invalid signed notification must not be acknowledged');
            requireCondition(json_decode((string) $response->getContent(), true, 8, JSON_THROW_ON_ERROR) === ['maintenance' => false, 'error' => ['code' => 'unavailable']], 'Unexpected notification error');
        } finally { $kernel->terminate($request, $response); }
    }
    foreach (['fr-FR' => 'fr', 'de-DE' => 'en'] as $language => $locale) {
        $request = Request::create('https://api.qualification.test/apiopen/facebook-login/deletion-status?code='.str_repeat('0', 64), 'GET', [], [], [],
            ['HTTP_ACCEPT_LANGUAGE' => $language]);
        $response = $kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, false);
        try {
            requireCondition($response->getStatusCode() === 404, 'Unknown receipt must not be acknowledged');
            requireCondition($response->headers->get('Content-Language') === $locale, 'Unexpected receipt locale');
            requireCondition($response->headers->hasCacheControlDirective('no-store'), 'Missing receipt no-store');
            $dictionary = require dirname(__DIR__, 3).'/translations/facebook_login.'.$locale.'.php';
            requireCondition(str_contains((string) $response->getContent(), $dictionary['receipt.unavailable']), 'Native translator failed to load module dictionary');
        } finally { $kernel->terminate($request, $response); }
    }
    foreach (['receipts', 'fences'] as $table) {
        requireCondition((int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_facebook_login_'.$table) === 0, 'Rejected notification must not create data');
    }
    requireCondition((int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_facebook_login_attempts') === 0, 'Rejected requests must not create attempts');
    requireCondition((int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_facebook_login_identities') === 0, 'Rejected requests must not create identities');
} finally {
    $kernel->shutdown();
}

echo "Native migrated Back, persisted default Settings and fourteen HTTP rejection/default scenarios qualified.\n";
