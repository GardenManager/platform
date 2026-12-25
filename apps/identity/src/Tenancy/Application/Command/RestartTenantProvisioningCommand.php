<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * Provisions a tenant again whose provisioning failed, inside the tenant; with $takeOver also one that is still provisioning, in
 * place of its run.
 */
#[NoPermissionRequired(reason: 'Only an operator with a console in the cell dispatches it.')]
final readonly class RestartTenantProvisioningCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public bool $takeOver = false,
    ) {}
}
