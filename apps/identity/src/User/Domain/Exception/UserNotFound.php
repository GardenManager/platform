<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Uuid;

final class UserNotFound extends ProblemException
{
    public static function withPrincipalId(Uuid $principalId): self
    {
        return new self(
            sprintf('Principal %s has no user record; POST /v1/me/session creates it.', $principalId->toRfc4122()),
            ['principal_id' => $principalId->toRfc4122()],
        );
    }

    public function type(): string
    {
        return 'user-not-found';
    }

    public function title(): string
    {
        return 'User not found';
    }

    public function status(): int
    {
        return 404;
    }
}
