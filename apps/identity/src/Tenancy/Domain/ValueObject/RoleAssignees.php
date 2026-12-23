<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\ValueObject;

/**
 * How many users and groups a role is assigned to.
 */
final readonly class RoleAssignees
{
    public function __construct(
        public int $users,
        public int $groups,
    ) {}

    public function none(): bool
    {
        return 0 === $this->total();
    }

    public function total(): int
    {
        return $this->users + $this->groups;
    }
}
