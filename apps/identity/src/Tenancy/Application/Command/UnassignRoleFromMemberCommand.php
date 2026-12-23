<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Takes a role back from a member of the tenant, who may still hold it through a group.
 */
#[RequiresPermission('can_manage_roles', accessChange: true)]
final readonly class UnassignRoleFromMemberCommand implements Command
{
    /**
     * @param Uuid $userId the principal id of the member
     */
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $roleId,
        public Uuid $userId,
    ) {}
}
