<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

/**
 * What making the authorization tuples of an object what its rows grant changed: the tuples it wrote, which were
 * missing, and those it deleted, which no row grants.
 */
final readonly class AccessRepair
{
    public function __construct(
        public int $written,
        public int $deleted,
    ) {}

    public function changedAnything(): bool
    {
        return 0 !== $this->written || 0 !== $this->deleted;
    }
}
