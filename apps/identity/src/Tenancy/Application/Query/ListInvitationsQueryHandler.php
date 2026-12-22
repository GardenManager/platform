<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\IdPage;
use GardenManager\Identity\Tenancy\Application\View\InvitationsView;
use GardenManager\Identity\Tenancy\Application\View\InvitationView;
use GardenManager\Identity\Tenancy\Domain\Entity\Invitation;
use GardenManager\Identity\Tenancy\Domain\Persistence\InvitationRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Ulid;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListInvitationsQueryHandler
{
    public const int PAGE_SIZE = 50;

    public function __construct(
        private InvitationRepository $invitations,
        private ClockInterface $clock,
        private int $pageSize = self::PAGE_SIZE,
    ) {}

    public function __invoke(ListInvitationsQuery $query): InvitationsView
    {
        $page = IdPage::read(
            $query->after,
            $query->before,
            $this->pageSize,
            fn(?Ulid $after, int $limit): array => $this->invitations->ofTenantAfter($query->tenantId, $after, $limit),
            fn(Ulid $before, int $limit): array => $this->invitations->ofTenantBefore($query->tenantId, $before, $limit),
            static fn(Invitation $invitation): Ulid => $invitation->id(),
        );
        $now = $this->clock->now();

        return new InvitationsView(
            array_map(static fn(Invitation $invitation): InvitationView => InvitationView::of($invitation, $now), $page->items),
            $page->nextAfter,
            $page->previousBefore,
        );
    }
}
