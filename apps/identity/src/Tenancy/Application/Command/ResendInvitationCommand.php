<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * Sends an open invitation again with a new link, which replaces the earlier one, and a new expiry.
 */
#[RequiresPermission('can_manage_members', accessChange: true)]
final readonly class ResendInvitationCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $invitationId,
    ) {}
}
