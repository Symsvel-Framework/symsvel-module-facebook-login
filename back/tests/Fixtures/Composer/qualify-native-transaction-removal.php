<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use SymSvel\Tooling\Composer\ComposerTransactionRunner;
use SymSvel\Tooling\Module\ModuleMigrationRegistry;

$root = realpath($argv[1] ?? '');
$source = realpath(dirname(__DIR__, 4));
if ($root === false || $source === false || basename($root) !== 'backend' ||
    !is_link($root.'/vendor/symsvel-framework/module-facebook-login') ||
    realpath($root.'/vendor/symsvel-framework/module-facebook-login') !== $source ||
    getenv('APP_ENV') !== 'test' ||
    getenv('DATABASE_URL') !== 'sqlite:///'.$root.'/var/qualification.sqlite' ||
    !is_file($root.'/var/qualification.sqlite') ||
    !is_file(dirname($root).'/app/package.json') ||
    trim((string) file_get_contents($root.'/.env.local')) !== 'DATABASE_URL="'.getenv('DATABASE_URL').'"') {
    throw new RuntimeException('An isolated installed qualification workspace is required.');
}
require $root.'/vendor/autoload.php';

function ensure(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}

$workspace = dirname($root);
$registry = new ModuleMigrationRegistry();
$receipts = $registry->read($workspace);
$facebook = array_filter($receipts, static fn (string $key): bool => str_starts_with($key, 'facebook-login/'), ARRAY_FILTER_USE_KEY);
ensure(count($facebook) === 7, 'Expected seven native Facebook migration receipts.');
$retainedReceipts = array_diff_key($receipts, $facebook);
$svelte = json_decode((string) file_get_contents($root.'/.symsvel/svelte-files.json'), true, 32, JSON_THROW_ON_ERROR);
$facebookFiles = array_filter($svelte, static fn (string $path): bool => str_contains($path, '/facebook-login/'), ARRAY_FILTER_USE_KEY);
$retainedFiles = array_diff_key($svelte, $facebookFiles);
ensure(count($facebookFiles) > 6 && count($retainedFiles) > 0, 'Missing native App ownership witnesses.');

$db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $root.'/var/qualification.sqlite']);
$db->executeStatement('PRAGMA foreign_keys = ON');
try {
    $user = $db->fetchAssociative('SELECT * FROM symsvel_users WHERE email = ?', ['fixture789@gmail.com']);
    ensure($user !== false, 'Missing retained fixture user.');
    ensure((int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_facebook_login_identities') === 0, 'Synthetic association must already be unlinked.');
    ensure($db->fetchOne('SELECT value FROM symsvel_settings WHERE setting_key = ?', ['facebook-login.enabled']) === '0', 'Provider must already be disabled.');
    // Advance only the synthetic receipt expiration after the active-receipt refusal.
    $db->executeStatement('UPDATE symsvel_facebook_login_receipts SET expires_at = ?', [time() - 1]);
    $retainedGoogle = [];
    foreach (['symsvel_google_login_identities', 'symsvel_google_login_attempts', 'symsvel_users'] as $table) {
        $retainedGoogle[$table] = $db->fetchAllAssociative('SELECT * FROM '.$table.' ORDER BY '.($table === 'symsvel_users' ? 'id' : ($table === 'symsvel_google_login_identities' ? 'subject_hash' : 'state_hash')));
    }
    $retainedSettings = $db->fetchAllAssociative("SELECT * FROM symsvel_settings WHERE setting_key LIKE 'google-login.%' ORDER BY setting_key");
    ensure((int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_facebook_login_identities') === 0, 'Association remains.');
    $versions = $db->fetchFirstColumn('SELECT version FROM doctrine_migration_versions ORDER BY version');
    $removedVersions = array_column($facebook, 'doctrine');
    $retainedVersions = array_values(array_diff($versions, $removedVersions));
} finally {
    $db->close();
}

// Explicit fixture-only representation of the Flex registration boundary.
$bundlePath = $root.'/config/bundles.php';
$bundles = require $bundlePath;
$facebookBundle = 'SymSvel\\Module\\FacebookLogin\\FacebookLoginBundle';
ensure(isset($bundles[$facebookBundle]), 'Missing original Facebook fixture bundle.');
unset($bundles[$facebookBundle]);
$configuration = "<?php\n\n\$bundles = ".var_export($bundles, true).";\n"
    .'$native = require dirname(__DIR__).\'/.symsvel/bundles.php\';'."\n"
    .'if (in_array('.var_export($facebookBundle, true).', $native, true)) {'."\n"
    .'    $bundles['.var_export($facebookBundle, true)."] = ['all' => true];\n}\nreturn \$bundles;\n";
ensure(file_put_contents($bundlePath, $configuration) !== false, 'Could not prepare fixture bundle registration.');
$manifest = json_decode((string) file_get_contents($root.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
ensure(($manifest['scripts']['auto-scripts'] ?? null) === [
    'cache:clear' => 'symfony-cmd', 'assets:install %PUBLIC_DIR%' => 'symfony-cmd',
], 'Unexpected Back auto-scripts.');
// Equivalent Symfony console commands without the disabled Flex plugin.
$manifest['scripts']['auto-scripts'] = [
    '@php bin/console cache:clear --no-interaction',
    '@php bin/console assets:install public --no-interaction',
];
ensure(file_put_contents($root.'/composer.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n") !== false, 'Could not prepare fixture scripts.');

(new ComposerTransactionRunner())->run($root, ['remove', 'symsvel-framework/module-facebook-login', '--no-interaction'], static function (string $message): void {
    echo $message;
});
clearstatcache();

ensure(!file_exists($root.'/vendor/symsvel-framework/module-facebook-login') && !is_link($root.'/vendor/symsvel-framework/module-facebook-login'), 'Facebook Composer package remains.');
$lock = json_decode((string) file_get_contents($root.'/composer.lock'), true, 32, JSON_THROW_ON_ERROR);
ensure(!in_array('symsvel-framework/module-facebook-login', array_column($lock['packages'], 'name'), true), 'Facebook remains locked.');
ensure($registry->read($workspace) === $retainedReceipts, 'Unexpected native migration receipts after removal.');
foreach ($facebook as $receipt) {
    ensure(!is_file($root.'/migrations/'.substr($receipt['doctrine'], strlen('DoctrineMigrations\\')).'.php'), 'Facebook compiled migration remains.');
}
ensure(!is_file($root.'/config/routes/facebook-login.yaml'), 'Facebook route import remains.');
ensure(!in_array($facebookBundle, require $root.'/.symsvel/bundles.php', true), 'Facebook bundle remains mapped.');
$next = json_decode((string) file_get_contents($root.'/.symsvel/svelte-files.json'), true, 32, JSON_THROW_ON_ERROR);
ensure($next === $retainedFiles, 'Unexpected retained Svelte ownership inventory.');
foreach ($facebookFiles as $path => $hash) {
    ensure(!file_exists($workspace.'/'.$path), 'Managed Facebook resource remains: '.$path);
}
foreach ($retainedFiles as $path => $hash) {
    ensure(is_file($workspace.'/'.$path) && hash_file('sha256', $workspace.'/'.$path) === $hash, 'Retained resource changed: '.$path);
}
$translations = json_decode((string) file_get_contents($root.'/.symsvel/translation-sources.json'), true, 32, JSON_THROW_ON_ERROR);
ensure(!in_array('facebook-login', array_column($translations['entries'], 'module'), true), 'Facebook translation source remains.');
ensure(count(array_filter($translations['entries'], static fn (array $entry): bool => $entry['scope'] === 'bo' && $entry['module'] === 'google-login')) === 10, 'Retained Google BO metadata source changed.');
ensure(!is_file($workspace.'/.symsvel/migration-recovery.json'), 'Unexpected recovery journal.');

$db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $root.'/var/qualification.sqlite']);
try {
    $schema = $db->createSchemaManager();
    foreach (['identities', 'attempts', 'receipts', 'fences'] as $table) {
        ensure(!$schema->tablesExist(['symsvel_facebook_login_'.$table]), 'Facebook table remains: '.$table);
    }
    foreach ($retainedGoogle as $table => $rows) {
        ensure($db->fetchAllAssociative('SELECT * FROM '.$table.' ORDER BY '.($table === 'symsvel_users' ? 'id' : ($table === 'symsvel_google_login_identities' ? 'subject_hash' : 'state_hash'))) === $rows, 'Retained data changed: '.$table);
    }
    ensure($db->fetchAllAssociative("SELECT * FROM symsvel_settings WHERE setting_key LIKE 'google-login.%' ORDER BY setting_key") === $retainedSettings, 'Google Settings changed.');
    ensure($db->fetchFirstColumn('SELECT version FROM doctrine_migration_versions ORDER BY version') === $retainedVersions, 'Unexpected Doctrine metadata after removal.');
    ensure((int) $db->fetchOne("SELECT COUNT(*) FROM symsvel_settings WHERE setting_key LIKE 'facebook-login.%'") === 0, 'Facebook settings remain.');
    ensure($db->fetchAssociative('SELECT * FROM symsvel_users WHERE id = ?', [$user['id']]) === $user, 'Retained user changed.');
} finally {
    $db->close();
}
echo "Native Composer removal completed; Facebook package, migrations, settings, routes and App resources removed; retained user and module resources preserved.\n";
