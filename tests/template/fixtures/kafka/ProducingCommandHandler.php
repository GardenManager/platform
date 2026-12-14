<?php

declare(strict_types=1);

namespace GardenManager\Probe\Example\Infrastructure\Kafka;

use RdKafka\Producer;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class ProducingCommandHandler
{
    public function __construct(private Producer $producer) {}

    public function __invoke(object $command): void
    {
        $this->producer->flush(1000);
    }
}
