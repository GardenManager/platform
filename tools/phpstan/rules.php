<?php

declare(strict_types=1);

use GardenManager\PHPStan\AuthorizationWriteArrayRule;
use GardenManager\PHPStan\AuthorizationWriteCallableRule;
use GardenManager\PHPStan\AuthorizationWriteRule;
use GardenManager\PHPStan\KafkaConsumerCloseArrayRule;
use GardenManager\PHPStan\KafkaConsumerCloseCallableRule;
use GardenManager\PHPStan\KafkaConsumerCloseRule;
use GardenManager\PHPStan\LocalStaticRule;
use GardenManager\PHPStan\WorkerExitCallableRule;
use GardenManager\PHPStan\WorkerExitRule;
use GardenManager\PHPStan\WorkerStateRule;
use GardenManager\PHPStan\WorkflowHandlerRule;
use GardenManager\PHPStan\WorkflowPayloadClassRule;
use GardenManager\PHPStan\WorkflowPayloadRule;
use GardenManager\PHPStan\WorkflowStartTest;

require_once __DIR__ . '/src/WorkerState.php';
require_once __DIR__ . '/src/ServiceClass.php';
require_once __DIR__ . '/src/WorkerStateRule.php';
require_once __DIR__ . '/src/LocalStaticRule.php';
require_once __DIR__ . '/src/WorkerExitRule.php';
require_once __DIR__ . '/src/WorkerExitCallableRule.php';
require_once __DIR__ . '/src/KafkaConsumerCloseRule.php';
require_once __DIR__ . '/src/KafkaConsumerCloseCallableRule.php';
require_once __DIR__ . '/src/KafkaConsumerCloseArrayRule.php';
require_once __DIR__ . '/src/AuthorizationWriteRule.php';
require_once __DIR__ . '/src/AuthorizationWriteCallableRule.php';
require_once __DIR__ . '/src/AuthorizationWriteArrayRule.php';
require_once __DIR__ . '/src/PayloadType.php';
require_once __DIR__ . '/src/WorkflowPayloadRule.php';
require_once __DIR__ . '/src/WorkflowPayloadClassRule.php';
require_once __DIR__ . '/src/WorkflowHandlerRule.php';
require_once __DIR__ . '/src/WorkflowStartTest.php';

return [
    'rules' => [
        WorkerStateRule::class,
        LocalStaticRule::class,
        WorkerExitRule::class,
        WorkerExitCallableRule::class,
        KafkaConsumerCloseRule::class,
        KafkaConsumerCloseCallableRule::class,
        KafkaConsumerCloseArrayRule::class,
        AuthorizationWriteRule::class,
        AuthorizationWriteCallableRule::class,
        AuthorizationWriteArrayRule::class,
        WorkflowPayloadRule::class,
        WorkflowPayloadClassRule::class,
        WorkflowHandlerRule::class,
    ],
    'services' => [
        ['class' => WorkflowStartTest::class, 'tags' => ['phpat.test']],
    ],
];
