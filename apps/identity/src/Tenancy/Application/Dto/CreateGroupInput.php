<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Dto;

final readonly class CreateGroupInput
{
    public function __construct(
        public string $name = '',
        public string $description = '',
    ) {}
}
