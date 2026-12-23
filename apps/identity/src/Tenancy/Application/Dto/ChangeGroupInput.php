<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Dto;

/**
 * What a merge patch changes of a group; a field that is missing or null stays as it is.
 */
final readonly class ChangeGroupInput
{
    public function __construct(
        public ?string $name = null,
        public ?string $description = null,
    ) {}
}
