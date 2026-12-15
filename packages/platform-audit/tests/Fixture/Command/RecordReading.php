<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture\Command;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * A change that its handler makes without the entity manager and records with the AuditEmitter itself.
 */
#[RequiresPermission('can_manage_beds')]
final readonly class RecordReading implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $sensorId,
        public int $before,
        public int $after,
    ) {}
}
