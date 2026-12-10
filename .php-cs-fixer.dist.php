<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;
use PhpCsFixer\Runner\Parallel\ParallelConfigFactory;

// QA_LINT_PATHS: absolute paths, one per line, set by tools/qa; unset means the whole repository.
$targets = array_values(array_filter(
    explode("\n", (string) getenv('QA_LINT_PATHS')),
    static fn(string $path): bool => '' !== $path,
));

// Symfony writes config/reference.php of an app in debug mode.
$finder = Finder::create()
    ->ignoreDotFiles(false)
    ->notPath('#(^|/)(vendor|var|node_modules)/#')
    ->notPath('#(^|/)config/reference\.php$#');

if ($targets === []) {
    $finder
        ->in(__DIR__)
        ->exclude(['.git', '.idea', 'tests/qa/fixtures']);
} else {
    $finder
        ->in(array_values(array_filter($targets, is_dir(...))))
        ->append(array_values(array_filter($targets, is_file(...))));
}

return new Config()
    ->setFinder($finder)
    ->setCacheFile(__DIR__ . '/var/qa/php-cs-fixer/' . hash('xxh128', implode("\n", $targets)) . '.cache')
    ->setParallelConfig(ParallelConfigFactory::detect())
    ->setRiskyAllowed(true)
    ->setUnsupportedPhpVersionAllowed(true)
    ->setRules([
        '@PER-CS3x0' => true,
        '@PER-CS3x0:risky' => true,
        '@PHP8x5Migration' => true,
        '@PHP8x5Migration:risky' => true,
        'no_unused_imports' => true,
        'ordered_imports' => ['imports_order' => ['class', 'function', 'const'], 'sort_algorithm' => 'alpha'],
    ]);
