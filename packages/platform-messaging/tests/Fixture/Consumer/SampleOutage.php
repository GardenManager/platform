<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Fixture\Consumer;

use GardenManager\Platform\Messaging\Consumer\TransientFailure;
use RuntimeException;

final class SampleOutage extends RuntimeException implements TransientFailure {}
