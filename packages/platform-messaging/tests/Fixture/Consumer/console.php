<?php

declare(strict_types=1);

use GardenManager\Platform\Messaging\Tests\Fixture\Consumer\ConsumerKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

// The console of ConsumerKernel, with the topics of CONSUMER_TOPICS and the recorded types of CONSUMER_RECORDED.
exit(new Application(ConsumerKernel::fromEnvironment())->run());
