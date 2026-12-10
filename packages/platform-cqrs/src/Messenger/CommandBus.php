<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Messenger;

use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class CommandBus
{
    public function __construct(
        private MessageBusInterface $commandBus,
    ) {}

    public function dispatch(Command $command): void
    {
        $this->commandBus->dispatch($command);
    }
}
