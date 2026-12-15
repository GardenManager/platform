<?php

declare(strict_types=1);

use GardenManager\Platform\Messaging\Tests\Fixture\Relay\RelayKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

// The console of RelayKernel; RELAY_FAULT=kill-before-mark gives the relay that kills itself.
exit(new Application(new RelayKernel('kill-before-mark' === getenv('RELAY_FAULT')))->run());
