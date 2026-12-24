<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Fixture\AuditLog;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * Changes a resource of the tenant that exists in the audit log only.
 */
#[NoPermissionRequired(reason: 'A fixture that changes no data of a tenant.')]
final readonly class ChangeProbeCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $id,
    ) {}
}
