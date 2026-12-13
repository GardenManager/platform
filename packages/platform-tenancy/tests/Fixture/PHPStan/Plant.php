<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Fixture\PHPStan;

use Symfony\Component\Uid\Ulid;

final readonly class Plant
{
    public function __construct(
        private Ulid $tenantId,
    ) {}

    public function tenantId(): Ulid
    {
        return $this->tenantId;
    }
}
