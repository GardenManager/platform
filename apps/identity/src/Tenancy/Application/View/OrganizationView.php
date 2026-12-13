<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\View;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use Symfony\Component\Uid\Ulid;

final readonly class OrganizationView
{
    public function __construct(
        public Ulid $id,
        public string $name,
        public bool $personal,
        public DateTimeImmutable $createdAt,
    ) {}

    public static function of(Organization $organization): self
    {
        return new self($organization->id(), $organization->name(), null !== $organization->personalPrincipalId(), $organization->createdAt());
    }
}
