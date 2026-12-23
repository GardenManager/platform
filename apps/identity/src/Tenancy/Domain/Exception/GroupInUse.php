<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;

final class GroupInUse extends ProblemException
{
    public static function by(Ulid $tenantId, Ulid $groupId, int $members): self
    {
        return new self(
            sprintf('Group %s has %d member(s); confirm=true deletes it with its memberships.', $groupId, $members),
            ['tenant_id' => (string) $tenantId, 'group_id' => (string) $groupId, 'members' => $members],
        );
    }

    public function type(): string
    {
        return 'group-in-use';
    }

    public function title(): string
    {
        return 'Group in use';
    }

    public function status(): int
    {
        return 409;
    }
}
