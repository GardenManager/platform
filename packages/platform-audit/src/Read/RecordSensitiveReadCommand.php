<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Read;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * Records a sensitive read of the tenant, or of the cell without one, by its principal.
 */
#[NoPermissionRequired(reason: 'It records an answer whose query checked its permission.')]
final readonly class RecordSensitiveReadCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public ?Ulid $tenantId,
        public AuditedRead $read,
    ) {}
}
