<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Fixture\System;

use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * A handler of the command bus that dispatches events, among whose listeners one uses the system connection.
 */
final readonly class HandlerWithEventDispatcher
{
    public function __construct(
        private EventDispatcherInterface $dispatcher,
    ) {}

    public function __invoke(object $command): void
    {
        $this->dispatcher->dispatch($command);
    }
}
