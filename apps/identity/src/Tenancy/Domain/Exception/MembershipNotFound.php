<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

final class MembershipNotFound extends ProblemException
{
    public static function ofUser(Ulid $tenantId, Uuid $userId): self
    {
        return new self(
            sprintf('User %s is no member of tenant %s.', $userId->toRfc4122(), $tenantId),
            ['tenant_id' => (string) $tenantId, 'user_id' => $userId->toRfc4122()],
        );
    }

    public function type(): string
    {
        return 'membership-not-found';
    }

    public function title(): string
    {
        return 'Membership not found';
    }

    public function status(): int
    {
        return 404;
    }
}
