<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\View;

use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use Symfony\Component\Uid\Ulid;

final readonly class RoleView
{
    /**
     * @param list<string> $permissions
     */
    public function __construct(
        public Ulid $id,
        public Ulid $tenantId,
        public ?string $name,
        public ?string $defaultRole,
        public array $permissions,
        public int $version,
    ) {}

    public static function of(Role $role): self
    {
        return new self($role->id(), $role->tenantId(), $role->name(), $role->defaultRole()?->value, array_column($role->permissions(), 'value'), $role->version());
    }
}
