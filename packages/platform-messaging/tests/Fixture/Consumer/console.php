<?php

declare(strict_types=1);

use GardenManager\Platform\Messaging\Tests\Fixture\Consumer\ConsumerKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

exit(new Application(new ConsumerKernel())->run());
