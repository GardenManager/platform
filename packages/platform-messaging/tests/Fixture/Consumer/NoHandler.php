<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Fixture\Consumer;

use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventHandler;

/**
 * A handler that does nothing, for the tests in which a scripted processor stands in for it.
 */
final class NoHandler implements EventHandler
{
    public function handle(ConsumedEvent $event): void {}
}
