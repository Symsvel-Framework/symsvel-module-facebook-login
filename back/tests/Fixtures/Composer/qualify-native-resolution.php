<?php

declare(strict_types=1);

// Extend the real Back native solver fixture in a disposable workspace.
// Never change a project's Composer manifest, install vendors or run Flex.
$source = realpath(dirname(__DIR__, 4));
$target = realpath($argv[1] ?? '');
$mode = $argv[2] ?? '';
$head = $argv[3] ?? '';
$googleSource = realpath($argv[4] ?? '');
$google = 'symsvel-framework/module-google-login';
$googleHead = '13166736444ce6edbc348c7c48d16977af254bbf';
if ($googleSource === false || !is_file($googleSource.'/composer.json') || $source === false || $target === false || $source === $target ||
    !is_dir($target) || !in_array($mode, ['--prepare', '--verify'], true) ||
    !preg_match('/^[a-f0-9]{40}$/D', $head)) {
    throw new RuntimeException('A separate native fixture directory and Facebook Login HEAD are required.');
}

// Settings ownership is based on canonical source paths, not package names.
$sourcePrefix = rtrim($source, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
$googlePrefix = rtrim($googleSource, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
if (str_starts_with($sourcePrefix, $googlePrefix) || str_starts_with($googlePrefix, $sourcePrefix)) {
    throw new RuntimeException('Qualification requires disjoint Google and Facebook source roots.');
}

$pins = [
    'module-auth' => ['dev-dev', '7491f6d51e05d2c00551ce7fbbea4bd5e808b9b0'],
    'module-settings' => ['dev-dev', '50a3e3f9ad14a35eed9b797a71864272d8f3aa20'],
    'module-two-factor' => ['dev-dev', '632d40d52ff4887f590a64bb238a3161c8d9aa84'],
    'module-users' => ['dev-dev', '9ba8652a600fd54a28310b6213a62bb33b5c5d52'],
    'module-gdpr' => ['dev-dev', 'da9cc767011b2957dd735c21560b46daa04074ea'],
    'module-tracking' => ['dev-dev', '9798ef0e70b653a03b2eba4e2f3d5a5ac7a2acb7'],
    'tooling' => ['dev-dev', '6bac0cd82a9b17bfde44807a5282a07ddd54ae22'],
];
$manifest = json_decode((string) file_get_contents($target.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
$facebook = 'symsvel-framework/module-facebook-login';
if (($manifest['name'] ?? null) !== 'symsvel-framework/back' ||
    ($manifest['require']['symsvel-framework/module-users'] ?? null) === null) {
    throw new RuntimeException('The Back native all-components fixture is required.');
}
if ($mode === '--prepare') {
    if (is_file($target.'/composer.lock') || is_dir($target.'/vendor') ||
        isset($manifest['require'][$facebook])) {
        throw new RuntimeException('The native resolution fixture must be fresh.');
    }
    foreach ($pins as $slug => [$branch, $sha]) {
        $package = 'symsvel-framework/'.$slug;
        $constraint = $branch; // Normal dev graph; verify the integrated revision in the lock.
        if ($slug === 'tooling') {
            $manifest['require-dev'][$package] = $constraint;
        } else {
            $manifest['require'][$package] = $constraint;
        }
    }
    $manifest['require'][$facebook] = 'dev-dev';
    $manifest['require'][$google] = 'dev-dev';
    // Allow only Symfony Runtime to generate its real autoload_runtime.php.
    // Flex and all other Composer plugins remain disabled in this fixture.
    $manifest['config']['allow-plugins'] = ['symfony/runtime' => true, '*' => false];
    array_unshift($manifest['repositories'], [
        'type' => 'path',
        'url' => $source,
        'options' => ['symlink' => true, 'versions' => [$facebook => 'dev-dev']],
    ]);
    array_unshift($manifest['repositories'], [
        'type' => 'path', 'url' => $googleSource,
        'options' => ['symlink' => true, 'versions' => [$google => 'dev-dev']],
    ]);
    $manifest['repositories'][] = [
        'type' => 'vcs',
        'url' => 'https://github.com/Symsvel-Framework/symsvel-module-tracking.git',
    ];
    // Predeclare the exact official fallback after both isolated path repositories.
    $manifest['repositories']['module-facebook-login-dev'] = [
        'type' => 'vcs', 'url' => 'https://github.com/Symsvel-Framework/symsvel-module-facebook-login.git',
    ];
    file_put_contents($target.'/composer.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    exit(0);
}

$lock = json_decode((string) file_get_contents($target.'/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
$packages = array_column(array_merge($lock['packages'], $lock['packages-dev']), null, 'name');
foreach ($pins as $slug => [$branch, $sha]) {
    $package = 'symsvel-framework/'.$slug;
    $resolved = $packages[$package] ?? [];
    if (($resolved['version'] ?? null) !== $branch || ($resolved['source']['reference'] ?? null) !== $sha) {
        throw new RuntimeException($package.' did not resolve to the qualified revision.');
    }
    echo $package.' '.$branch.' '.$sha."\n";
}
foreach (array_merge($manifest['require'], $manifest['require-dev']) as $package => $constraint) {
    if (!str_starts_with($package, 'symsvel-framework/') || $constraint !== 'dev-dev') {
        continue;
    }
    if (($packages[$package]['version'] ?? null) !== 'dev-dev') {
        throw new RuntimeException($package.' did not resolve to dev-dev.');
    }
}
$resolved = $packages[$facebook]['dist'] ?? [];
if (($resolved['type'] ?? null) !== 'path' ||
    realpath($resolved['url'] ?? '') !== $source ||
    ($resolved['reference'] ?? null) !== $head) {
    throw new RuntimeException('Facebook Login did not resolve to the exact checked-out source.');
}
echo $facebook.' dev-dev '.$head."\n";

$resolvedGoogle = $packages[$google]['dist'] ?? [];
if (($resolvedGoogle['type'] ?? null) !== 'path' || realpath($resolvedGoogle['url'] ?? '') !== $googleSource || ($resolvedGoogle['reference'] ?? null) !== $googleHead) {
    throw new RuntimeException('Google Login did not resolve to the qualified source.');
}
echo $google.' dev-dev '.$googleHead."\n";
