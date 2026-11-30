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
    throw new RuntimeException('The isolated installed qualification workspace is required.');
}

require $root.'/vendor/autoload.php';
$workspace = dirname($root);
$registry = new ModuleMigrationRegistry();
$receipts = $registry->read($workspace);
$facebook = array_filter($receipts, static fn (string $key): bool => str_starts_with($key, 'facebook-login/'), ARRAY_FILTER_USE_KEY);
if (count($facebook) !== 7) {
    throw new RuntimeException('Expected seven native Facebook receipts in the workspace registry.');
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function fixtureDb(string $root): \Doctrine\DBAL\Connection
{
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $root.'/var/qualification.sqlite']);
    $db->executeStatement('PRAGMA foreign_keys = ON');
    return $db;
}

function snapshot(string $root, array $facebook): array
{
    $paths = [
        $root.'/composer.json',
        $root.'/composer.lock',
        $root.'/config/bundles.php',
        $root.'/config/routes/facebook-login.yaml',
        $root.'/.symsvel/bundles.php',
        $root.'/.symsvel/svelte-files.json',
        $root.'/.symsvel/translation-sources.json',
        dirname($root).'/app/src/routes/facebook-login/callback/+page.svelte',
        dirname($root).'/app/src/lib/modules/facebook-login/LoginAction.svelte',
        dirname($root).'/app/src/lib/modules/facebook-login/ProfileSecurity.svelte',
        dirname($root).'/app/src/lib/translations/facebook-login/en.ts',
        dirname($root).'/app/src/lib/translations/facebook-login/fr.ts',
        dirname($root).'/bo/src/lib/modules/facebook-login/README.md',
        dirname($root).'/bo/src/lib/modules/facebook-login/index.ts',
        dirname($root).'/bo/src/lib/translations/facebook-login/en.ts',
        dirname($root).'/bo/src/lib/translations/facebook-login/fr.ts',
        dirname($root).'/bo/src/lib/translations/google-login/en.ts',
        dirname($root).'/bo/src/lib/translations/google-login/fr.ts',
    ];
    foreach ($facebook as $receipt) {
        $paths[] = $root.'/migrations/'.substr($receipt['doctrine'], strlen('DoctrineMigrations\\')).'.php';
    }
    $result = [];
    foreach ($paths as $path) {
        check(is_file($path), 'Missing rollback witness: '.$path);
        $result[$path] = hash_file('sha256', $path);
    }
    return $result;
}

$db = fixtureDb($root);
try {
    // All data comes from the earlier isolated coexistence fixture.
    $owner = (int) $db->fetchOne('SELECT id FROM symsvel_users WHERE email = ?', ['fixture789@gmail.com']);
    check($owner > 0, 'Missing retained coexistence owner');
    check((int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_facebook_login_identities') === 1, 'Expected one remaining fixture association');
    check((int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_google_login_identities') === 1, 'Expected retained Google association');
    $retainedGoogle = $db->fetchAllAssociative('SELECT * FROM symsvel_google_login_identities ORDER BY subject_hash');
    // Synthetic receipts only: control the clock boundary without waiting 30 days.
    $db->executeStatement('UPDATE symsvel_facebook_login_receipts SET expires_at = ?', [time() + 3600]);
    check((int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_facebook_login_receipts') > 0, 'Expected a fixture receipt');
} finally {
    $db->close();
}

foreach ([['0', true, 'facebook-login.removal.linked_accounts'], ['1', false, 'facebook-login.removal.enabled'],
          ['0', false, 'facebook-login.removal.active_receipts']] as [$enabled, $linked, $reason]) {
    $db = fixtureDb($root);
    try {
        $db->update('symsvel_settings', ['value' => $enabled], ['setting_key' => 'facebook-login.enabled']);
        if (!$linked) {
            // Deliberately remove only the synthetic association, not a real user link.
            $db->delete('symsvel_facebook_login_identities', ['user_id' => $owner]);
        }
        $metadata = $db->fetchFirstColumn('SELECT version FROM doctrine_migration_versions ORDER BY version');
        $metaReceipts = $db->fetchAllAssociative('SELECT * FROM symsvel_facebook_login_receipts ORDER BY event_hash');
    } finally {
        $db->close();
    }

    $files = snapshot($root, $facebook);
    try {
        (new ComposerTransactionRunner())->run($root, ['remove', 'symsvel-framework/module-facebook-login', '--no-interaction'], static function (string $message): void {
            echo $message;
        });
        throw new LogicException('Native Composer transaction unexpectedly accepted removal.');
    } catch (RuntimeException $failure) {
        check(str_contains($failure->getMessage(), 'Composer operation cancelled and dependencies restored'), 'Native rollback not verified: '.$failure->getMessage());
        check(str_contains($failure->getMessage(), 'Version20261130100002'), 'Expected Facebook removal guard to abort first.');
        check(str_contains($failure->getMessage(), $reason), 'Unexpected refusal reason: '.$failure->getMessage());
    }
    clearstatcache();
    check($registry->read($workspace) === $receipts, 'Migration receipts changed during refusal.');
    check(snapshot($root, $facebook) === $files, 'Managed files changed during refusal.');
    check(realpath($root.'/vendor/symsvel-framework/module-facebook-login') === $source, 'Facebook package no longer installed.');
    check(!is_file($workspace.'/.symsvel/migration-recovery.json'), 'Unexpected migration recovery journal.');
    check(!is_file($workspace.'/.symsvel/module-removal-recovery.json'), 'Unexpected removal recovery journal.');

    $db = fixtureDb($root);
    try {
        check($db->fetchFirstColumn('SELECT version FROM doctrine_migration_versions ORDER BY version') === $metadata, 'Doctrine metadata changed.');
        check($db->fetchOne('SELECT value FROM symsvel_settings WHERE setting_key = ?', ['facebook-login.enabled']) === $enabled, 'Provider setting not restored.');
        check((int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_facebook_login_identities') === ($linked ? 1 : 0), 'Associations changed.');
        check($db->fetchAllAssociative('SELECT * FROM symsvel_google_login_identities ORDER BY subject_hash') === $retainedGoogle, 'Google association changed during refusal');
        check($db->fetchAllAssociative('SELECT * FROM symsvel_facebook_login_receipts ORDER BY event_hash') === $metaReceipts, 'Meta receipts changed during refusal');
        check($db->fetchOne('SELECT email FROM symsvel_users WHERE id = ?', [$owner]) === 'fixture789@gmail.com', 'Native user changed.');
    } finally {
        $db->close();
    }
}

echo "Native Composer transaction refused three unsafe Facebook removals and restored SQL, receipts and managed files.\n";
