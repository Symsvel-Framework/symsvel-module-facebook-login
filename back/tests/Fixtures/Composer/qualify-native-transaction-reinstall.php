<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use SymSvel\Tooling\Composer\ComposerTransactionRunner;
use SymSvel\Tooling\Module\ModuleMigrationRegistry;
use SymSvel\Tooling\Update\ProjectChannel;

$root = realpath($argv[1] ?? '');
$source = realpath(dirname(__DIR__, 4));
$package = 'symsvel-framework/module-facebook-login';
if ($root === false || $source === false || basename($root) !== 'backend' ||
    !is_file($root.'/vendor/autoload.php') ||
    file_exists($root.'/vendor/'.$package) || is_link($root.'/vendor/'.$package) ||
    getenv('APP_ENV') !== 'test' ||
    getenv('DATABASE_URL') !== 'sqlite:///'.$root.'/var/qualification.sqlite' ||
    !is_file($root.'/var/qualification.sqlite') ||
    !is_file(dirname($root).'/app/package.json') ||
    trim((string) file_get_contents($root.'/.env.local')) !== 'DATABASE_URL="'.getenv('DATABASE_URL').'"') {
    throw new RuntimeException('The isolated previously removed qualification workspace is required.');
}
require $root.'/vendor/autoload.php';

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$workspace = dirname($root);
$manifest = json_decode((string) file_get_contents($root.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
verify(!isset($manifest['require'][$package]), 'Facebook already required.');
$paths = array_values(array_filter($manifest['repositories'], static fn (array $repo): bool =>
    ($repo['type'] ?? null) === 'path' && ($repo['url'] ?? null) === $source &&
    ($repo['options']['versions'][$package] ?? null) === 'dev-dev' &&
    ($repo['options']['symlink'] ?? null) === true
));
verify(count($paths) === 1, 'Original isolated path repository missing.');
$repositories = $manifest['repositories'];
$priority = array_values($repositories);
$position = array_search($paths[0], $priority, true);
verify($position !== false && $position <= 1, 'Both isolated provider paths must precede VCS repositories.');
foreach (array_slice($priority, 0, $position) as $entry) {
    verify(($entry['type'] ?? null) === 'path' && isset($entry['options']['versions']['symsvel-framework/module-google-login']), 'Unexpected repository precedes Facebook path.');
}
verify(($repositories['module-facebook-login-dev'] ?? null) === [
    'type' => 'vcs',
    'url' => 'https://github.com/Symsvel-Framework/symsvel-module-facebook-login.git',
], 'The exact native dev fallback must already be registered.');


$registry = new ModuleMigrationRegistry();
$before = $registry->read($workspace);
verify($before !== [] && !array_filter(array_keys($before), static fn (string $key): bool => str_starts_with($key, 'facebook-login/')), 'Unexpected receipt inventory before reinstall.');
$files = json_decode((string) file_get_contents($root.'/.symsvel/svelte-files.json'), true, 32, JSON_THROW_ON_ERROR);

$db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $root.'/var/qualification.sqlite']);
try {
    $owner = $db->fetchAssociative('SELECT * FROM symsvel_users WHERE email = ?', ['fixture789@gmail.com']);
    verify($owner !== false, 'Retained fixture user missing.');
    foreach (['identities', 'attempts', 'receipts', 'fences'] as $table) {
        verify(!$db->createSchemaManager()->tablesExist(['symsvel_facebook_login_'.$table]), 'Facebook table unexpectedly present: '.$table);
    }
    $retainedGoogle = [];
    foreach (['symsvel_google_login_identities', 'symsvel_google_login_attempts', 'symsvel_users'] as $table) {
        $retainedGoogle[$table] = $db->fetchAllAssociative('SELECT * FROM '.$table.' ORDER BY '.($table === 'symsvel_users' ? 'id' : ($table === 'symsvel_google_login_identities' ? 'subject_hash' : 'state_hash')));
    }
    $retainedSettings = $db->fetchAllAssociative("SELECT * FROM symsvel_settings WHERE setting_key LIKE 'google-login.%' ORDER BY setting_key");
    $versions = $db->fetchFirstColumn('SELECT version FROM doctrine_migration_versions ORDER BY version');
} finally {
    $db->close();
}

// The native dev fallback is already registered after the canonical path.
// Tooling validates the existing entry rather than prepending a new VCS repository.
ProjectChannel::write($root, ProjectChannel::DEV);
(new ComposerTransactionRunner())->run($root, ['require', $package.':dev-dev', '--no-interaction'], static function (string $message): void {
    echo $message;
});
clearstatcache();
verify(is_link($root.'/vendor/'.$package) && realpath($root.'/vendor/'.$package) === $source, 'Reinstall did not use the original source.');
$after = $registry->read($workspace);
$facebook = array_filter($after, static fn (string $key): bool => str_starts_with($key, 'facebook-login/'), ARRAY_FILTER_USE_KEY);
verify(count($facebook) === 7 && array_diff_key($after, $facebook) === $before, 'Reinstallation changed unrelated migration receipts.');
foreach ($facebook as $receipt) {
    verify(is_file($root.'/migrations/'.substr($receipt['doctrine'], strlen('DoctrineMigrations\\')).'.php'), 'Reinstalled compiled migration missing.');
}
$next = json_decode((string) file_get_contents($root.'/.symsvel/svelte-files.json'), true, 32, JSON_THROW_ON_ERROR);
foreach ($files as $path => $hash) {
    verify(($next[$path] ?? null) === $hash && hash_file('sha256', $workspace.'/'.$path) === $hash, 'Unrelated App resource changed: '.$path);
}
verify(is_file($root.'/config/routes/facebook-login.yaml'), 'Reinstalled route import missing.');
verify(in_array('SymSvel\\Module\\FacebookLogin\\FacebookLoginBundle', require $root.'/.symsvel/bundles.php', true), 'Reinstalled bundle missing.');
verify(!is_file($workspace.'/.symsvel/migration-recovery.json'), 'Unexpected migration recovery journal.');

$db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $root.'/var/qualification.sqlite']);
try {
    $expected = array_merge($versions, array_column($facebook, 'doctrine'));
    sort($expected, SORT_STRING);
    verify($db->fetchFirstColumn('SELECT version FROM doctrine_migration_versions ORDER BY version') === $expected, 'Doctrine history not restored exactly once.');
    verify($db->fetchAssociative('SELECT * FROM symsvel_users WHERE id = ?', [$owner['id']]) === $owner, 'Retained user changed during reinstall.');
    verify((int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_facebook_login_identities') === 0, 'Old association resurrected.');
    foreach (['attempts', 'receipts', 'fences'] as $table) {
        verify((int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_facebook_login_'.$table) === 0, 'Old Facebook data resurrected: '.$table);
    }
    foreach ($retainedGoogle as $table => $rows) {
        verify($db->fetchAllAssociative('SELECT * FROM '.$table.' ORDER BY '.($table === 'symsvel_users' ? 'id' : ($table === 'symsvel_google_login_identities' ? 'subject_hash' : 'state_hash'))) === $rows, 'Retained data changed: '.$table);
    }
    verify($db->fetchAllAssociative("SELECT * FROM symsvel_settings WHERE setting_key LIKE 'google-login.%' ORDER BY setting_key") === $retainedSettings, 'Google Settings changed.');
    verify($db->fetchOne('SELECT value FROM symsvel_settings WHERE setting_key = ?', ['facebook-login.enabled']) === '0', 'Reinstalled provider must be disabled.');
    verify((int) $db->fetchOne("SELECT COUNT(*) FROM symsvel_translations WHERE scope = 'app' AND translation_key LIKE 'facebook-login.%' AND language IN ('en','fr')") === 52, 'Native bilingual translation rows missing or duplicated.');
    verify((int) $db->fetchOne("SELECT COUNT(*) FROM symsvel_translations WHERE scope = 'bo' AND translation_key LIKE 'facebook-login.%' AND language IN ('en','fr')") === 8, 'Native bilingual Facebook BO metadata rows missing or duplicated.');
    verify((int) $db->fetchOne("SELECT COUNT(*) FROM symsvel_translations WHERE scope = 'bo' AND translation_key LIKE 'google-login.%' AND language IN ('en','fr')") === 10, 'Retained Google BO metadata rows missing or duplicated.');
} finally {
    $db->close();
}
echo "Native Composer reinstall restored the seven migrations, default settings and bilingual App resources without resurrecting authorization data.\n";
