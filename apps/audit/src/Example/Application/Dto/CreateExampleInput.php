<?php

declare(strict_types=1);

namespace GardenManager\Audit\Example\Application\Dto;

final readonly class CreateExampleInput
{
    public function __construct(
        public string $name = '',
    ) {}
}
