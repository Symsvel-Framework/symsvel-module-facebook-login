<?php

declare(strict_types=1);

// Disposable installed Back fixture. No Flex catalog writes or real database.
$root = realpath($argv[1] ?? '');
if ($root === false || !is_file($root.'/vendor/autoload.php') ||
    !is_link($root.'/vendor/symsvel-framework/module-facebook-login') ||
    realpath($root.'/vendor/symsvel-framework/module-facebook-login') !== realpath(dirname(__DIR__, 4))) {
    throw new RuntimeException('An isolated installed Back qualification directory is required.');
}
$facebookSource = realpath($root.'/vendor/symsvel-framework/module-facebook-login');
$googleSource = realpath($root.'/vendor/symsvel-framework/module-google-login');
if ($facebookSource === false || $googleSource === false || !is_link($root.'/vendor/symsvel-framework/module-google-login')
    || str_starts_with($facebookSource.DIRECTORY_SEPARATOR, $googleSource.DIRECTORY_SEPARATOR)
    || str_starts_with($googleSource.DIRECTORY_SEPARATOR, $facebookSource.DIRECTORY_SEPARATOR)) {
    throw new RuntimeException('Installed provider source roots must be disjoint.');
}
require $root.'/vendor/autoload.php';

$facebookBundle = \SymSvel\Module\FacebookLogin\FacebookLoginBundle::class;
$nativeMap = require $root.'/.symsvel/bundles.php';
$bundlesPath = $root.'/config/bundles.php';
$bundles = require $bundlesPath;
if (!in_array($facebookBundle, $nativeMap, true) || !in_array(\SymSvel\Module\GoogleLogin\GoogleLoginBundle::class, $nativeMap, true)) {
    throw new RuntimeException('Facebook bundle missing from the native Tooling bundle map.');
}
// Flex is deliberately disabled: register the exact bundle map emitted by
// Back precache in the temporary fixture, not in any tracked Back config.
foreach ($nativeMap as $bundle) {
    $bundles[$bundle] = ['all' => true];
}
file_put_contents($bundlesPath, "<?php\n\nreturn ".var_export($bundles, true).";\n");

$import = $root.'/config/routes/facebook-login.yaml';
if (!is_file($import) || !str_contains((string) file_get_contents($import), '../../vendor/symsvel-framework/module-facebook-login/back/src/Controller/')) {
    throw new RuntimeException('Facebook route import missing after native precache.');
}
$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'test';
$_SERVER['APP_DEBUG'] = $_ENV['APP_DEBUG'] = '0';
$_SERVER['APP_SECRET'] = $_ENV['APP_SECRET'] = 'qualification-only-not-a-production-secret';
(new \Symfony\Component\Dotenv\Dotenv())->bootEnv($root.'/.env');
$kernel = new \App\Kernel('test', false);
try {
    $kernel->boot();
    $routes = $kernel->getContainer()->get('router')->getRouteCollection();
    $expected = [
        'symsvel_facebook_data_deletion' => '/apiopen/facebook-login/data-deletion',
        'symsvel_facebook_deauthorize' => '/apiopen/facebook-login/deauthorize',
        'symsvel_facebook_deletion_status' => '/apiopen/facebook-login/deletion-status',
        'symsvel_facebook_login_start' => '/apiopen/facebook-login/start',
        'symsvel_facebook_login_status' => '/apiopen/facebook-login/status',
        'symsvel_facebook_profile_complete' => '/api/facebook-login/profile/complete',
        'symsvel_facebook_profile_start' => '/api/facebook-login/profile/start',
        'symsvel_facebook_profile_status' => '/api/facebook-login/profile/status',
        'symsvel_facebook_profile_unlink' => '/api/facebook-login/profile/unlink',
        'symsvel_google_login_start' => '/apiopen/google-login/start',
        'symsvel_google_login_status' => '/apiopen/google-login/status',
        'symsvel_google_profile_complete' => '/api/google-login/profile/complete',
        'symsvel_google_profile_start' => '/api/google-login/profile/start',
        'symsvel_google_profile_status' => '/api/google-login/profile/status',
        'symsvel_google_profile_unlink' => '/api/google-login/profile/unlink',
    ];
    $actual = [];
    foreach ($routes->all() as $name => $route) {
        if (!str_starts_with($name, 'symsvel_facebook_') && !str_starts_with($name, 'symsvel_google_')) {
            continue;
        }
        if ($route->getMethods() !== ($name === 'symsvel_facebook_deletion_status' ? ['GET'] : ['POST'])) {
            throw new RuntimeException('Unexpected HTTP methods on '.$name);
        }
        $actual[$name] = $route->getPath();
    }
    ksort($actual);
    if ($actual !== $expected) {
        throw new RuntimeException('Unexpected installed Facebook routes: '.json_encode($actual, JSON_THROW_ON_ERROR));
    }
} finally {
    $kernel->shutdown();
}
echo "Installed Back kernel, nine Facebook and six Google routes and shutdown qualified.\n";
