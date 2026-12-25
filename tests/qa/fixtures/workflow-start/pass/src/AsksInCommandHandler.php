<?php

declare(strict_types=1);

namespace GardenManager\Garden;

use GardenManager\Platform\Temporal\Start\WorkflowStarts;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class AsksInCommandHandler
{
    public function __construct(private WorkflowStarts $workflows) {}

    public function __invoke(string $command): void
    {
        $this->workflows->enqueue($command);
    }
}
