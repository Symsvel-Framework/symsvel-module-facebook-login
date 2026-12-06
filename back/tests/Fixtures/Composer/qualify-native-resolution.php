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
$googleHead = '604541b74eceed70dc34583397b83b5e7e305879';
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
    'core' => ['v1.3.0', '167918c6bd4bd43c9e6fb82693a5720d5282350e'],
    'tooling' => ['v1.5.0', '7fe034da84ad04af37d6805ef256597fefb6f5dd'],
    'module-admins' => ['v1.1.0', '619cce28f824e6bb17458c3274e120b86fd0e9ae'],
    'module-acls' => ['v1.0.2', '55ebc5c474d5cf7d94e421861bcb050088328999'],
    'module-settings' => ['v1.0.3', '260798f9bd5ce55fc274052e27201c9bd45fb7d8'],
    'module-roles' => ['v1.0.2', 'eb2bf99d960a9b5316ed4a7a4abe2c317555a397'],
    'module-languages' => ['v1.0.2', '230da88c49dfc313a196395420ee383f13fd5824'],
    'module-countries' => ['v1.0.3', '29b5059dea8dc7310e3da51ab9c4762380875996'],
    'module-documents' => ['v1.0.0', 'd497d43103aeabf01d27ba70a7b7f095f98fac33'],
    'module-mails' => ['v1.1.0', '77a572ca64a44233a05e3fccf82ba5cd2958cec0'],
    'module-auth' => ['v1.2.0', 'e69809d13d324a3774045dd7e461a60a241a59db'],
    'module-gdpr' => ['v1.0.0', 'd97b940a98e309f1a2cd649e139567ae562754dc'],
    'module-two-factor' => ['v1.0.3', '41b2df7fa6d48ae8ec03f2bb2c261268be25d347'],
    'module-users' => ['v1.2.0', '17171358b0e4a126f513e7148f063870a99f6f11'],
    'module-tracking' => ['v1.0.0', '4eeabceabeecd180f18aab6a9f4ec17f3a3a3cac'],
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
        $constraint = $branch; // Published stable dependency; verify tag and exact source in the lock.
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
