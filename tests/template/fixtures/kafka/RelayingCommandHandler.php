<?php

declare(strict_types=1);

namespace GardenManager\Probe\Example\Infrastructure\Kafka;

use GardenManager\Platform\Messaging\Relay\Publisher;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RelayingCommandHandler
{
    public function __construct(private Publisher $publisher) {}

    public function __invoke(object $command): void
    {
        $this->publisher->wait(1000);
    }
}
