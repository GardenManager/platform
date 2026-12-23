<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\View\InvitationsView;
use GardenManager\Identity\Tenancy\Domain\Enum\InvitationState;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use InvalidArgumentException;
use Symfony\Component\Uid\Ulid;

/**
 * A page of the invitations of the tenant, the newest first, with $state only those in it: the first page, the page
 * after the invitation $after or the page before the invitation $before.
 *
 * @implements Query<InvitationsView>
 */
#[RequiresPermission('can_manage_members')]
final readonly class ListInvitationsQuery implements Query
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public ?Ulid $after = null,
        public ?Ulid $before = null,
        public ?InvitationState $state = null,
    ) {
        if (null !== $after && null !== $before) {
            throw new InvalidArgumentException('A page of the invitations starts after an invitation or ends before one, not both.');
        }
    }
}
