<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\View;

use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use Symfony\Component\Uid\Ulid;

final readonly class GroupView
{
    public function __construct(
        public Ulid $id,
        public Ulid $tenantId,
        public string $name,
        public string $description,
        public int $memberCount,
        public int $revision,
    ) {}

    public static function of(Group $group): self
    {
        return new self($group->id(), $group->tenantId(), $group->name(), $group->description(), $group->memberCount(), $group->revision());
    }
}
