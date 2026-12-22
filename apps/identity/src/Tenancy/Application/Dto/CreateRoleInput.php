<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Dto;

final readonly class CreateRoleInput
{
    /**
     * @param list<string> $permissions
     */
    public function __construct(
        public string $name = '',
        public array $permissions = [],
    ) {}
}
