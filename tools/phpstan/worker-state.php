<?php

declare(strict_types=1);

use GardenManager\PHPStan\LocalStaticRule;
use GardenManager\PHPStan\WorkerStateRule;

require_once __DIR__ . '/src/WorkerState.php';
require_once __DIR__ . '/src/ServiceClass.php';
require_once __DIR__ . '/src/WorkerStateRule.php';
require_once __DIR__ . '/src/LocalStaticRule.php';

return ['rules' => [WorkerStateRule::class, LocalStaticRule::class]];
