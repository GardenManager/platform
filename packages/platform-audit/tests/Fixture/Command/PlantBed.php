<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture\Command;

use DateTimeImmutable;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Creates a bed; with $fail, the handler throws once it has flushed the bed.
 */
#[RequiresPermission('can_manage_beds')]
final readonly class PlantBed implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $bedId,
        public Ulid $gardenId,
        public string $name,
        public DateTimeImmutable $plantedAt,
        public ?Uuid $gardenerId = null,
        public ?string $notes = null,
        public ?string $label = null,
        public ?string $lockCode = null,
        public ?string $contactEmail = null,
        public bool $fail = false,
    ) {}
}
