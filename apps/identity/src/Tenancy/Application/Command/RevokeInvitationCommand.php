<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * Closes an open invitation, whose link then no longer works.
 */
#[RequiresPermission('can_manage_members', accessChange: true)]
final readonly class RevokeInvitationCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $invitationId,
    ) {}
}
