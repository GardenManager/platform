<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\View\PresentedInvitationView;
use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use Symfony\Component\Uid\Ulid;

/**
 * What the invitation of the token with the hash invites the principal to, asked inside its tenant.
 *
 * @implements Query<PresentedInvitationView>
 */
#[NoPermissionRequired(reason: 'The token of an invitation admits whoever presents it, who has to see what it invites to.')]
final readonly class GetPresentedInvitationQuery implements Query
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public string $tokenHash,
    ) {}
}
