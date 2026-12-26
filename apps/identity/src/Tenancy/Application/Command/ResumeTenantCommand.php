<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Makes a suspended tenant active again inside the tenant; a workflow then writes the access of its users. For an active
 * tenant it changes nothing, unless the workflow of a resumption did not end: another run then takes its place.
 */
#[RequiresPermission('can_manage_tenants', object: 'cell', accessChange: true)]
final readonly class ResumeTenantCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Uuid $cellId,
        public Ulid $tenantId,
    ) {}
}
