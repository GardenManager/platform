<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Entity\Invitation;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationClosed;
use Psr\Clock\ClockInterface;

/**
 * Revokes an invitation in the transaction of a command that holds the lock of its row, erases its address from the
 * recorded answers and emits the event.
 */
final readonly class InvitationRevocation
{
    public function __construct(
        private TenancyEvents $events,
        private InvitationAnswers $answers,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws InvitationClosed when it was accepted or revoked
     */
    public function revoke(Invitation $invitation): void
    {
        $invitation->revoke($this->clock->now());
        $this->answers->eraseAddress($invitation);
        $this->events->invitationRevoked($invitation);
    }
}
