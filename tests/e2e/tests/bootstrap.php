<?php

declare(strict_types=1);

use GardenManager\E2e\Environment;
use GardenManager\E2e\Readiness;

require dirname(__DIR__) . '/vendor/autoload.php';

// The artifacts of a run are those of its own failures.
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator(Environment::artifacts(), FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST,
);
foreach ($iterator as $file) {
    assert($file instanceof SplFileInfo);
    $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
}

Readiness::waitUntilRouted();
