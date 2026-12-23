<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Takes a user out of a group of the tenant; the user stays a member of the tenant.
 */
#[RequiresPermission('can_manage_groups', accessChange: true)]
final readonly class RemoveGroupMemberCommand implements Command
{
    /**
     * @param Uuid $userId the principal id of the user
     */
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $groupId,
        public Uuid $userId,
    ) {}
}
