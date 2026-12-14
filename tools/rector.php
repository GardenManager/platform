<?php

declare(strict_types=1);

use Rector\Configuration\RectorConfigBuilder;

/** @var Closure(string, string...): RectorConfigBuilder $base */
$base = require dirname(__DIR__) . '/rector.base.php';

return $base(dirname(__DIR__), '.php-cs-fixer.dist.php', 'rector.base.php', 'deptrac.base.php', 'tools/rector.php', 'tools/phpstan/src', 'tools/phpstan/worker-state.php')
    ->withAutoloadPaths([__DIR__ . '/php-cs-fixer/vendor/autoload.php', __DIR__ . '/deptrac/vendor/autoload.php']);
