<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;

final class GroupNotFound extends ProblemException
{
    public static function withId(Ulid $tenantId, Ulid $groupId): self
    {
        return new self(
            sprintf('Group %s does not exist in tenant %s.', $groupId, $tenantId),
            ['tenant_id' => (string) $tenantId, 'group_id' => (string) $groupId],
        );
    }

    public function type(): string
    {
        return 'group-not-found';
    }

    public function title(): string
    {
        return 'Group not found';
    }

    public function status(): int
    {
        return 404;
    }
}
