<?php

declare(strict_types=1);

// CI-only: use the native Git driver for public SymSvel VCS repositories.
// Do not modify source constraints, repository order, or third-party repositories.
$path = $argv[1] ?? '';
if (basename($path) !== 'composer.json' || !is_file($path) || is_link($path)) {
    throw new RuntimeException('A disposable Composer manifest is required.');
}
$manifest = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
$count = 0;
foreach ($manifest['repositories'] ?? [] as $key => $repository) {
    if ($key !== 'module-facebook-login-dev' && ($repository['type'] ?? null) === 'vcs'
        && preg_match('~^https://github\.com/Symsvel-Framework/symsvel-[a-z0-9-]+(?:\.git)?$~D', $repository['url'] ?? '')) {
        $manifest['repositories'][$key]['type'] = 'git';
        ++$count;
    }
}
if ($count === 0) {
    throw new RuntimeException('No public SymSvel repositories in qualification manifest.');
}
if (file_put_contents($path, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n") === false) {
    throw new RuntimeException('Unable to prepare qualification manifest.');
}
