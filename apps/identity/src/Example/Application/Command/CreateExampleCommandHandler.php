<?php

declare(strict_types=1);

namespace GardenManager\Identity\Example\Application\Command;

use GardenManager\Identity\Example\Domain\Entity\Example;
use GardenManager\Identity\Example\Domain\Persistence\ExampleRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class CreateExampleCommandHandler
{
    public function __construct(
        private ExampleRepository $examples,
    ) {}

    public function __invoke(CreateExampleCommand $command): void
    {
        $this->examples->add(new Example($command->exampleId, $command->tenantId, $command->name));
    }
}
