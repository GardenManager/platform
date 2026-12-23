<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;

/**
 * The user or the tenant sent as many emails of invitations as it may for now.
 */
final class InvitationLimitReached extends ProblemException
{
    private int $retryAfter = 1;

    public static function until(int $seconds): self
    {
        $problem = new self('The user or the tenant sent too many invitations.', ['retry_after' => $seconds]);
        $problem->retryAfter = max(1, $seconds);

        return $problem;
    }

    public function type(): string
    {
        return 'invitation-limit-reached';
    }

    public function title(): string
    {
        return 'Invitation limit reached';
    }

    public function status(): int
    {
        return 429;
    }

    public function retryAfter(): int
    {
        return $this->retryAfter;
    }
}
