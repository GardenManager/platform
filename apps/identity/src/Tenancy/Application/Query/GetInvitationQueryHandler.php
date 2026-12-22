<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\View\InvitationView;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\InvitationRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetInvitationQueryHandler
{
    public function __construct(
        private InvitationRepository $invitations,
        private ClockInterface $clock,
    ) {}

    public function __invoke(GetInvitationQuery $query): InvitationView
    {
        $invitation = $this->invitations->find($query->tenantId, $query->invitationId) ?? throw InvitationNotFound::withId($query->tenantId, $query->invitationId);

        return InvitationView::of($invitation, $this->clock->now());
    }
}
