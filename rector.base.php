<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\Configuration\RectorConfigBuilder;

/**
 * Rector rules of every project. A project's rector.php returns the result for its own directory;
 * the installed packages of the project choose the Symfony, Doctrine, PHPUnit and Twig rules.
 *
 * $paths are project-relative directories and files, by default those of a Symfony application;
 * missing ones are skipped.
 */
return static function (string $projectDir, string ...$paths): RectorConfigBuilder {
    $paths = [] === $paths ? ['bin', 'config', 'public', 'src', 'tests'] : $paths;
    $existing = array_values(array_filter(
        array_map(static fn(string $path): string => $projectDir . '/' . $path, $paths),
        file_exists(...),
    ));

    $config = RectorConfig::configure()
        ->withPaths($existing)
        // Written by Symfony in debug mode.
        ->withSkip([$projectDir . '/config/reference.php'])
        ->withCache($projectDir . '/var/qa/rector')
        ->withPhpSets(php86: true);

    return file_exists($projectDir . '/vendor/composer/installed.json') ? $config->withComposerBased() : $config;
};
