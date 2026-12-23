<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\View;

use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use Symfony\Component\Uid\Ulid;

/**
 * A group that a member of the tenant is in.
 */
final readonly class MemberGroupView
{
    public function __construct(
        public Ulid $id,
        public string $name,
    ) {}

    public static function of(Group $group): self
    {
        return new self($group->id(), $group->name());
    }
}
