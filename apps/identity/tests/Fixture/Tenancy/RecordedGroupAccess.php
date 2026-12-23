<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Application\AccessRepair;
use GardenManager\Identity\Tenancy\Application\GroupAccess;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use LogicException;
use Symfony\Component\Uid\Ulid;

/**
 * The groups whose tuples a handler deleted; a sync is refused.
 */
final class RecordedGroupAccess implements GroupAccess
{
    /** @var list<string> */
    private array $removed = [];

    public function removeNow(Group $group): void
    {
        $this->removed[] = (string) $group->id();
    }

    public function syncGroup(Ulid $tenantId, Ulid $groupId): AccessRepair
    {
        throw new LogicException('A handler of the unit tests syncs no group.');
    }

    /**
     * @return list<string>
     */
    public function removed(): array
    {
        return $this->removed;
    }
}
