<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\InvitationDelivery;
use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Domain\Entity\Invitation;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationAlreadyOpen;
use GardenManager\Identity\Tenancy\Domain\Persistence\InvitationRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationToken;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class CreateInvitationCommandHandler
{
    public function __construct(
        private TenantRepository $tenants,
        private InvitationRepository $invitations,
        private InvitationDelivery $delivery,
        private TenancyEvents $events,
        private ClockInterface $clock,
    ) {}

    /**
     * Adds the invitation with the tenant locked, so that no other one for its address opens and nobody with it joins
     * meanwhile. The address of a member is refused before an open invitation for it, which could not be sent again.
     */
    public function __invoke(CreateInvitationCommand $command): void
    {
        $tenant = $this->tenants->findForUpdate($command->tenantId) ?? throw TenantNotFound::tenant($command->tenantId);
        $address = Invitation::address($command->email);
        $this->delivery->assertNoMember($command->tenantId, $address);
        $open = $this->invitations->findOpenFor($command->tenantId, $address);
        if (null !== $open) {
            throw InvitationAlreadyOpen::of($command->tenantId, $open->id());
        }
        $sender = $this->delivery->sender($command->principal, $tenant);

        $token = InvitationToken::generate();
        $invitation = Invitation::create($tenant, $command->invitationId, $sender->principalId, $command->email, $token, $this->clock->now());
        $this->invitations->add($invitation);
        $this->events->invitationCreated($invitation);
        $this->delivery->send($invitation, $token, $tenant, $sender);
    }
}
