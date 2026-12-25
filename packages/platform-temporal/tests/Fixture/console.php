<?php

declare(strict_types=1);

use GardenManager\Platform\Temporal\Tests\Fixture\StarterKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// The console of StarterKernel; STARTER_FAULT=kill-before-confirm gives the starter that kills itself.
exit(new Application(new StarterKernel('kill-before-confirm' === getenv('STARTER_FAULT')))->run());
