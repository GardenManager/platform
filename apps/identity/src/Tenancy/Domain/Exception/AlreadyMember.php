<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

final class AlreadyMember extends ProblemException
{
    public static function of(Ulid $tenantId, Uuid $userId): self
    {
        return new self(
            sprintf('User %s is a member of tenant %s already; the invitation stays open.', $userId->toRfc4122(), $tenantId),
            ['tenant_id' => (string) $tenantId, 'user_id' => $userId->toRfc4122()],
        );
    }

    public function type(): string
    {
        return 'already-member';
    }

    public function title(): string
    {
        return 'Already a member';
    }

    public function status(): int
    {
        return 409;
    }
}
