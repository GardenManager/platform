<?php

declare(strict_types=1);

namespace GardenManager\Garden;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Temporal\Client\WorkflowClient;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class StartsInCommandHandler
{
    public function __construct(private WorkflowClient $client) {}

    public function __invoke(string $command): void
    {
        $this->client->start($command);
    }
}
