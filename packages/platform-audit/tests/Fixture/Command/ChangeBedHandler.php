<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture\Command;

use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Platform\Audit\Tests\Fixture\Entity\Bed;
use GardenManager\Platform\Audit\Tests\Fixture\Entity\Garden;
use LogicException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class ChangeBedHandler
{
    public function __construct(private EntityManagerInterface $entityManager) {}

    public function __invoke(ChangeBed $command): void
    {
        $bed = $this->entityManager->find(Bed::class, ['tenantId' => $command->tenantId, 'id' => $command->bedId])
            ?? throw new LogicException('No such bed.');
        $bed->name = $command->name ?? $bed->name;
        $bed->status = $command->status ?? $bed->status;
        $bed->notes = $command->notes ?? $bed->notes;
        $bed->label = $command->label ?? $bed->label;
        $bed->lockCode = $command->lockCode ?? $bed->lockCode;
        $bed->contactEmail = $command->contactEmail ?? $bed->contactEmail;
        if (null !== $command->neighbourId) {
            $bed->neighbours->add($this->entityManager->getReference(Garden::class, $command->neighbourId) ?? throw new LogicException('No such garden.'));
        }
        if (null !== $command->gardenId) {
            $bed->garden = $this->entityManager->getReference(Garden::class, $command->gardenId) ?? throw new LogicException('No such garden.');
        }
    }
}
