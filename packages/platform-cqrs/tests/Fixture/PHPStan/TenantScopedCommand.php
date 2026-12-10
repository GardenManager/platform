<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Fixture\PHPStan;

use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

interface TenantScopedCommand extends Command
{
    public Ulid $tenantId { get; }
}
