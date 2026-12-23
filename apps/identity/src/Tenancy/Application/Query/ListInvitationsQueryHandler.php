<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\IdPage;
use GardenManager\Identity\Tenancy\Application\UserProfiles;
use GardenManager\Identity\Tenancy\Application\View\InvitationsView;
use GardenManager\Identity\Tenancy\Application\View\InvitationView;
use GardenManager\Identity\Tenancy\Application\View\ListedInvitationView;
use GardenManager\Identity\Tenancy\Domain\Entity\Invitation;
use GardenManager\Identity\Tenancy\Domain\Persistence\InvitationRepository;
use GardenManager\Identity\User\Application\View\UserProfileView;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListInvitationsQueryHandler
{
    public const int PAGE_SIZE = 50;

    public function __construct(
        private InvitationRepository $invitations,
        private UserProfiles $profiles,
        private ClockInterface $clock,
        private int $pageSize = self::PAGE_SIZE,
    ) {}

    public function __invoke(ListInvitationsQuery $query): InvitationsView
    {
        $page = IdPage::read(
            $query->after,
            $query->before,
            $this->pageSize,
            fn(?Ulid $after, int $limit): array => $this->invitations->newestOlderThan($query->tenantId, $after, $limit, $query->state),
            fn(Ulid $before, int $limit): array => $this->invitations->oldestNewerThan($query->tenantId, $before, $limit, $query->state),
            static fn(Invitation $invitation): Ulid => $invitation->id(),
        );
        $now = $this->clock->now();
        $inviters = $this->profiles->of($query->principal, array_map(static fn(Invitation $invitation): Uuid => $invitation->inviterId(), $page->items));

        return new InvitationsView(
            array_map(static fn(Invitation $invitation): ListedInvitationView => new ListedInvitationView(
                InvitationView::of($invitation, $now),
                $inviters[$invitation->inviterId()->toRfc4122()] ?? new UserProfileView($invitation->inviterId(), null, null),
            ), $page->items),
            $page->nextAfter,
            $page->previousBefore,
        );
    }
}
