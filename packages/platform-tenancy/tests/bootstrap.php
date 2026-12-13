<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

// PHPStan, for the rule tests; tools/qa installs it before running PHPUnit.
require __DIR__ . '/../../../tools/phpstan/vendor/autoload.php';

// The kernel of the tests runs without debug, so it never notices a changed bundle: each run builds it again.
$kernelCache = dirname(__DIR__) . '/var/qa/kernel';
if (is_dir($kernelCache)) {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($kernelCache, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        if ($file instanceof SplFileInfo) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
    }
}
