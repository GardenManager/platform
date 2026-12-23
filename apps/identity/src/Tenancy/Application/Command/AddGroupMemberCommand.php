<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Puts a member of the tenant into a group of it.
 */
#[RequiresPermission('can_manage_groups', accessChange: true)]
final readonly class AddGroupMemberCommand implements Command
{
    /**
     * @param Uuid $userId the principal id of the member
     */
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $groupId,
        public Uuid $userId,
    ) {}
}
