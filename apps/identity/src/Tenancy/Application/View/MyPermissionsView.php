<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\View;

final readonly class MyPermissionsView
{
    /**
     * @param list<non-empty-string> $permissions in the order of the catalog
     */
    public function __construct(
        public array $permissions,
    ) {}
}
