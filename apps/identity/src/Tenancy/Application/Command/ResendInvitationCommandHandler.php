<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\InvitationDelivery;
use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\InvitationRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationToken;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class ResendInvitationCommandHandler
{
    public function __construct(
        private TenantRepository $tenants,
        private InvitationRepository $invitations,
        private InvitationDelivery $delivery,
        private TenancyEvents $events,
        private ClockInterface $clock,
    ) {}

    /**
     * Sends the invitation again with the tenant locked, so that nobody with its address joins meanwhile.
     */
    public function __invoke(ResendInvitationCommand $command): void
    {
        $tenant = $this->tenants->findForUpdate($command->tenantId) ?? throw TenantNotFound::tenant($command->tenantId);
        $invitation = $this->invitations->findForUpdate($command->tenantId, $command->invitationId) ?? throw InvitationNotFound::withId($command->tenantId, $command->invitationId);
        $invitation->assertOpen();
        $this->delivery->assertNoMember($command->tenantId, $invitation->email() ?? '');
        $sender = $this->delivery->sender($command->principal, $tenant);

        $token = InvitationToken::generate();
        $invitation->resend($token, $this->clock->now());
        $this->events->invitationResent($invitation);
        $this->delivery->send($invitation, $token, $tenant, $sender);
    }
}
