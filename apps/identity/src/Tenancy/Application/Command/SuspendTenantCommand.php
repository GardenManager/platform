<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Suspends an active tenant inside the tenant: its users are refused from the commit on, and a workflow then deletes
 * their access. For a tenant that is suspended already it changes nothing, unless the workflow of the suspension did not
 * end: another run then takes its place.
 */
#[RequiresPermission('can_manage_tenants', object: 'cell', accessChange: true)]
final readonly class SuspendTenantCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Uuid $cellId,
        public Ulid $tenantId,
    ) {}
}
