<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Dto;

/**
 * The name of the tenant to delete, which confirms that it is the one that is meant.
 */
final readonly class DeleteTenantInput
{
    public function __construct(
        public string $name = '',
    ) {}
}
