<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * Assigns a role of the tenant to a group of the tenant, whose members then hold what the role permits.
 */
#[RequiresPermission('can_manage_roles', accessChange: true)]
final readonly class AssignRoleToGroupCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $roleId,
        public Ulid $groupId,
    ) {}
}
