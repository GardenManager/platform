<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * Makes the principal a member of the tenant and uses up the invitation whose token has the hash. It runs inside the
 * tenant.
 */
#[NoPermissionRequired(reason: 'The token of an invitation admits whoever presents it to its tenant.')]
final readonly class AcceptInvitationCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public string $tokenHash,
    ) {}
}
