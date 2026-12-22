<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\View;

use Symfony\Component\Uid\Ulid;

/**
 * A page of the invitations of the tenant: the next page starts after the invitation $nextAfter, the previous one ends
 * before the invitation $previousBefore, each null when there is no such page.
 */
final readonly class InvitationsView
{
    /**
     * @param list<InvitationView> $items
     */
    public function __construct(
        public array $items,
        public ?Ulid $nextAfter,
        public ?Ulid $previousBefore,
    ) {}
}
