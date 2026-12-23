<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\InvitationRevocation;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\InvitationRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RevokeInvitationCommandHandler
{
    public function __construct(
        private InvitationRepository $invitations,
        private InvitationRevocation $revocation,
    ) {}

    public function __invoke(RevokeInvitationCommand $command): void
    {
        $this->revocation->revoke($this->invitations->findForUpdate($command->tenantId, $command->invitationId) ?? throw InvitationNotFound::withId($command->tenantId, $command->invitationId));
    }
}
