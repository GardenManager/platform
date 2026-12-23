<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\View;

use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use Symfony\Component\Uid\Ulid;

/**
 * A role as an assignment names it: by the name the tenant gave it, or by the default role it is.
 */
final readonly class AssignedRoleView
{
    public function __construct(
        public Ulid $id,
        public ?string $name,
        public ?string $defaultRole,
    ) {}

    public static function of(Role $role): self
    {
        return new self($role->id(), $role->name(), $role->defaultRole()?->value);
    }
}
