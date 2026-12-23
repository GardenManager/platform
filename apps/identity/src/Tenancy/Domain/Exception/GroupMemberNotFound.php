<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

final class GroupMemberNotFound extends ProblemException
{
    public static function ofUser(Ulid $tenantId, Ulid $groupId, Uuid $userId): self
    {
        return new self(
            sprintf('User %s is not in group %s.', $userId->toRfc4122(), $groupId),
            ['tenant_id' => (string) $tenantId, 'group_id' => (string) $groupId, 'user_id' => $userId->toRfc4122()],
        );
    }

    public function type(): string
    {
        return 'group-member-not-found';
    }

    public function title(): string
    {
        return 'Group member not found';
    }

    public function status(): int
    {
        return 404;
    }
}
