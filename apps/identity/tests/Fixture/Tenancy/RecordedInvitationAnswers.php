<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Application\InvitationAnswers;
use GardenManager\Identity\Tenancy\Domain\Entity\Invitation;

/**
 * The invitations whose address a handler erased from the kept answers.
 */
final class RecordedInvitationAnswers implements InvitationAnswers
{
    /** @var list<string> */
    private array $erased = [];

    public function eraseAddress(Invitation $invitation): void
    {
        $this->erased[] = (string) $invitation->id();
    }

    /**
     * @return list<string>
     */
    public function erased(): array
    {
        return $this->erased;
    }
}
