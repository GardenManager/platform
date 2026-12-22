<?php

declare(strict_types=1);

use GardenManager\PHPStan\AuthorizationWriteRule;
use GardenManager\PHPStan\KafkaConsumerCloseArrayRule;
use GardenManager\PHPStan\KafkaConsumerCloseCallableRule;
use GardenManager\PHPStan\KafkaConsumerCloseRule;
use GardenManager\PHPStan\LocalStaticRule;
use GardenManager\PHPStan\WorkerStateRule;

require_once __DIR__ . '/src/WorkerState.php';
require_once __DIR__ . '/src/ServiceClass.php';
require_once __DIR__ . '/src/WorkerStateRule.php';
require_once __DIR__ . '/src/LocalStaticRule.php';
require_once __DIR__ . '/src/KafkaConsumerCloseRule.php';
require_once __DIR__ . '/src/KafkaConsumerCloseCallableRule.php';
require_once __DIR__ . '/src/KafkaConsumerCloseArrayRule.php';
require_once __DIR__ . '/src/AuthorizationWriteRule.php';

return ['rules' => [WorkerStateRule::class, LocalStaticRule::class, KafkaConsumerCloseRule::class, KafkaConsumerCloseCallableRule::class, KafkaConsumerCloseArrayRule::class, AuthorizationWriteRule::class]];
