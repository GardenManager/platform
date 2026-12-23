<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http;

use GardenManager\Identity\Tenancy\Application\InvitationAnswers;
use GardenManager\Identity\Tenancy\Domain\Entity\Invitation;
use GardenManager\Platform\Api\Idempotency\RecordedAnswers;

/**
 * The answers that platform-api recorded with their idempotency keys.
 */
final readonly class RecordedInvitationAnswers implements InvitationAnswers
{
    public function __construct(
        private RecordedAnswers $answers,
    ) {}

    public function eraseAddress(Invitation $invitation): void
    {
        $this->answers->erase($invitation->id(), 'email');
    }
}
