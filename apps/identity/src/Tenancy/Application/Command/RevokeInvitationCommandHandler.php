<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\InvitationAnswers;
use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\InvitationRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RevokeInvitationCommandHandler
{
    public function __construct(
        private InvitationRepository $invitations,
        private TenancyEvents $events,
        private InvitationAnswers $answers,
        private ClockInterface $clock,
    ) {}

    public function __invoke(RevokeInvitationCommand $command): void
    {
        $invitation = $this->invitations->findForUpdate($command->tenantId, $command->invitationId) ?? throw InvitationNotFound::withId($command->tenantId, $command->invitationId);
        $invitation->revoke($this->clock->now());
        $this->answers->eraseAddress($invitation);
        $this->events->invitationRevoked($invitation);
    }
}
