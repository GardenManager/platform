<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Example\Application\Command;

use GardenManager\Skeleton\Example\Domain\Entity\Example;
use GardenManager\Skeleton\Example\Domain\Persistence\ExampleRepository;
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
