<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Domain\Exception\InvitationAlreadyAccepted;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationExpired;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationRevoked;
use GardenManager\Identity\Tenancy\Domain\Persistence\InvitationRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Ulid;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class FindInvitationTenantQueryHandler
{
    public function __construct(
        private InvitationRepository $invitations,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws InvitationNotFound        when no invitation has the token
     * @throws InvitationAlreadyAccepted
     * @throws InvitationRevoked
     * @throws InvitationExpired
     */
    public function __invoke(FindInvitationTenantQuery $query): Ulid
    {
        $invitation = $this->invitations->findByTokenHash($query->tokenHash) ?? throw InvitationNotFound::forToken();
        $invitation->assertAcceptable($this->clock->now());

        return $invitation->tenantId;
    }
}
