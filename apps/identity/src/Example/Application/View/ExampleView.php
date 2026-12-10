<?php

declare(strict_types=1);

namespace GardenManager\Identity\Example\Application\View;

use Symfony\Component\Uid\Ulid;

final readonly class ExampleView
{
    public function __construct(
        public Ulid $id,
        public Ulid $tenantId,
        public string $name,
    ) {}
}
