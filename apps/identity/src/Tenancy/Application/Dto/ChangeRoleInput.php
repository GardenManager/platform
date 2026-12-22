<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Dto;

/**
 * What a merge patch changes of a role; a field that is missing or null stays as it is.
 */
final readonly class ChangeRoleInput
{
    /**
     * @param list<string>|null $permissions
     */
    public function __construct(
        public ?string $name = null,
        public ?array $permissions = null,
    ) {}
}
