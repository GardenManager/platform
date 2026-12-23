<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Removes a member from the tenant with every group and role the member has there; the principal may be that member.
 */
#[RequiresPermission('can_manage_members', accessChange: true)]
final readonly class RemoveMemberCommand implements Command
{
    /**
     * @param Uuid $userId the principal id of the member
     */
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Uuid $userId,
    ) {}
}
