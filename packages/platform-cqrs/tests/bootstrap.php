<?php

declare(strict_types=1);

use Symfony\Component\Filesystem\Filesystem;

require __DIR__ . '/../vendor/autoload.php';

// PHPStan, for the rule tests; tools/qa installs it before running PHPUnit.
require __DIR__ . '/../../../tools/phpstan/vendor/autoload.php';

// The test kernels run without debug, so a container cached by an earlier run would not see a change.
new Filesystem()->remove(__DIR__ . '/../var/qa/kernel');
