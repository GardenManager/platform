<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Application\View;

use Symfony\Component\Uid\Ulid;

/**
 * A role by the name the tenant gave it, or by the default role it is, whose name is a text of web.
 */
final readonly class AssignedRole
{
    public function __construct(
        public Ulid $id,
        public ?string $name,
        public ?string $defaultRole,
    ) {}
}
