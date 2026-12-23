<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Authorization;

use GardenManager\Platform\Api\Idempotency\KeyOwner;

/**
 * The idempotency keys of a request belong to its principal.
 */
final readonly class PrincipalKeyOwner implements KeyOwner
{
    public function __construct(
        private CurrentPrincipal $principal,
    ) {}

    public function owner(): string
    {
        $principal = $this->principal->get();

        return $principal->type->value . ':' . $principal->id;
    }
}
