<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * Takes a role back from a group, whose members lose it unless they hold it otherwise.
 */
#[RequiresPermission('can_manage_roles', accessChange: true)]
final readonly class UnassignRoleFromGroupCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $roleId,
        public Ulid $groupId,
    ) {}
}
