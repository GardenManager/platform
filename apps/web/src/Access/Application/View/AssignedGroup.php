<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Application\View;

use Symfony\Component\Uid\Ulid;

/**
 * A group of a tenant by its name, as an assignment of a role or a member names it.
 */
final readonly class AssignedGroup
{
    public function __construct(
        public Ulid $id,
        public string $name,
    ) {}
}
