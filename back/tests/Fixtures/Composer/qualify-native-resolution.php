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
$googleHead = '326010de661b2f05eede83573620b15b6fd4ac7a';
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
    'module-auth' => ['dev-feat/external-app-login', '4470541a092508162e12ee525d4226599306525e'],
    'module-settings' => ['dev-feat/persisted-setting-revisions', 'dae55b15855fd8cc63b802d58348eb0f3ef9cb8a'],
    'module-two-factor' => ['dev-feat/guarded-external-login', '21a53b0fbf192651b8d3ba22b5439861626ef998'],
    'module-users' => ['dev-feat/app-credential-confirmation', '1e680f63152db63ebe29b1de01b76b4f2eeb9e45'],
    'module-gdpr' => ['dev-dev', 'da9cc767011b2957dd735c21560b46daa04074ea'],
    'module-tracking' => ['dev-feat/exclude-oauth-callback', '341ab184562177697205f68d00f1cefeca92113a'],
    'tooling' => ['dev-dev', '0a6076c446c57d6e4313791695239c0e75f0e4f3'],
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
        $constraint = $branch.'#'.$sha.($branch === 'dev-dev' ? '' : ' as dev-dev');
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
