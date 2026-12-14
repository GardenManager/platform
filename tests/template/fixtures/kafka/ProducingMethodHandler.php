<?php

declare(strict_types=1);

namespace GardenManager\Probe\Example\Infrastructure\Kafka;

use RdKafka\Conf;
use RdKafka\Producer;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class ProducingMethodHandler
{
    #[AsMessageHandler('command.bus')]
    public function handle(object $command): void
    {
        new Producer(new Conf())->flush(1000);
    }
}
