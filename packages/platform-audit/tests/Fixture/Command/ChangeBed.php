<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture\Command;

use GardenManager\Platform\Audit\Tests\Fixture\Entity\BedStatus;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * Changes the fields of a bed that are given and adds a neighbouring garden; its handler leaves the flush to the bus.
 */
#[RequiresPermission('can_manage_beds')]
final readonly class ChangeBed implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $bedId,
        public ?string $name = null,
        public ?BedStatus $status = null,
        public ?Ulid $gardenId = null,
        public ?string $notes = null,
        public ?string $label = null,
        public ?string $lockCode = null,
        public ?string $contactEmail = null,
        public ?Ulid $neighbourId = null,
    ) {}
}
