<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Makes an owner of the tenant a member of it, who keeps their groups and roles; the principal may be that owner.
 */
#[RequiresPermission('can_manage_tenant', accessChange: true)]
final readonly class DemoteOwnerCommand implements Command
{
    /**
     * @param Uuid $userId the principal id of the owner
     */
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Uuid $userId,
    ) {}
}
