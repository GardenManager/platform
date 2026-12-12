<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Fixture\System;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * A controller whose action dispatches an event, among whose listeners one uses the system connection.
 */
final readonly class ActionWithEventDispatcher
{
    public function __invoke(EventDispatcherInterface $dispatcher): Response
    {
        $dispatcher->dispatch(new \stdClass());

        return new Response('dispatched');
    }
}
