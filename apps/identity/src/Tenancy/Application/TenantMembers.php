<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Application\View\TenantMembersView;
use GardenManager\Identity\Tenancy\Application\View\TenantMemberView;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use Symfony\Component\Uid\Ulid;

/**
 * Pages of the members of a tenant, of all of them or of those who are not in a group or have not got a role assigned
 * themselves.
 */
final readonly class TenantMembers
{
    public const int PAGE_SIZE = 50;

    public function __construct(
        private MembershipRepository $memberships,
        private UserProfiles $profiles,
        private int $pageSize = self::PAGE_SIZE,
    ) {}

    public function page(Principal $principal, Ulid $tenantId, ?Ulid $after, ?Ulid $before, ?Ulid $notInGroup = null, ?Ulid $withoutRole = null): TenantMembersView
    {
        $page = IdPage::read(
            $after,
            $before,
            $this->pageSize,
            fn(?Ulid $after, int $limit): array => $this->memberships->ofTenantAfter($tenantId, $after, $limit, $notInGroup, $withoutRole),
            fn(Ulid $before, int $limit): array => $this->memberships->ofTenantBefore($tenantId, $before, $limit, $notInGroup, $withoutRole),
            static fn(Membership $membership): Ulid => $membership->id(),
        );

        return new TenantMembersView($this->profiles->attach($principal, $page->items, TenantMemberView::of(...)), $page->nextAfter, $page->previousBefore);
    }
}
