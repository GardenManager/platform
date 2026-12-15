<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture\Command;

use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Platform\Audit\Tests\Fixture\Entity\Bed;
use GardenManager\Platform\Audit\Tests\Fixture\Entity\BedStatus;
use GardenManager\Platform\Audit\Tests\Fixture\Entity\Garden;
use LogicException;
use RuntimeException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class PlantBedHandler
{
    public function __construct(private EntityManagerInterface $entityManager) {}

    public function __invoke(PlantBed $command): void
    {
        $garden = $this->entityManager->getReference(Garden::class, $command->gardenId) ?? throw new LogicException('No such garden.');
        $this->entityManager->persist(new Bed(
            $command->tenantId,
            $command->bedId,
            $garden,
            $command->name,
            BedStatus::Planted,
            $command->plantedAt,
            $command->gardenerId,
            $command->notes,
            $command->label,
            $command->lockCode,
            $command->contactEmail,
        ));
        if ($command->fail) {
            $this->entityManager->flush();

            throw new RuntimeException('Failed after the bed was flushed.');
        }
    }
}
