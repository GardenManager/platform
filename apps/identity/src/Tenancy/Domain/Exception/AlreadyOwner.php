<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

final class AlreadyOwner extends ProblemException
{
    public static function of(Ulid $tenantId, Uuid $userId): self
    {
        return new self(
            sprintf('User %s is an owner of tenant %s already; a transfer names a member.', $userId->toRfc4122(), $tenantId),
            ['tenant_id' => (string) $tenantId, 'user_id' => $userId->toRfc4122()],
        );
    }

    public function type(): string
    {
        return 'already-owner';
    }

    public function title(): string
    {
        return 'Already an owner';
    }

    public function status(): int
    {
        return 409;
    }
}
