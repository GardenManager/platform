<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Makes a member of the tenant an owner in place of an owner, who stays a member.
 */
#[RequiresPermission('can_manage_tenant', accessChange: true)]
final readonly class TransferOwnershipCommand implements Command
{
    /**
     * @param Uuid $fromUserId the principal id of the owner
     * @param Uuid $toUserId   the principal id of the member
     */
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Uuid $fromUserId,
        public Uuid $toUserId,
    ) {}
}
