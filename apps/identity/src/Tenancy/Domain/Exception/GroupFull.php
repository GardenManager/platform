<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;

final class GroupFull extends ProblemException
{
    public static function of(Ulid $tenantId, Ulid $groupId): self
    {
        return new self(
            sprintf('Group %s has %d members, the most a group takes in.', $groupId, Group::MAX_MEMBERS),
            ['tenant_id' => (string) $tenantId, 'group_id' => (string) $groupId],
        );
    }

    public function type(): string
    {
        return 'group-full';
    }

    public function title(): string
    {
        return 'Group full';
    }

    public function status(): int
    {
        return 409;
    }
}
