<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Application\View;

/**
 * A role of a tenant with the permissions it holds, and the ETag that a change of it names, empty for one of a list.
 */
final readonly class Role
{
    /**
     * @param list<string> $permissions in the order of the catalog
     */
    public function __construct(
        public AssignedRole $named,
        public array $permissions,
        public string $etag = '',
    ) {}

    /**
     * Whether the role is a default role, which nobody changes or deletes.
     */
    public function isLocked(): bool
    {
        return null !== $this->named->defaultRole;
    }
}
