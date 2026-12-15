<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture\Command;

use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Platform\Audit\Tests\Fixture\Entity\Bed;
use LogicException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RemoveBedHandler
{
    public function __construct(private EntityManagerInterface $entityManager) {}

    public function __invoke(RemoveBed $command): void
    {
        $this->entityManager->remove(
            $this->entityManager->find(Bed::class, ['tenantId' => $command->tenantId, 'id' => $command->bedId])
                ?? throw new LogicException('No such bed.'),
        );
    }
}
