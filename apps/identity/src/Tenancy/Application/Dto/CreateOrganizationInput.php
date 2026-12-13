<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Dto;

final readonly class CreateOrganizationInput
{
    public function __construct(
        public string $name = '',
    ) {}
}
