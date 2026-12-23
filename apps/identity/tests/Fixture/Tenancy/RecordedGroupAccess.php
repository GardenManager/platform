<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Application\AccessRepair;
use GardenManager\Identity\Tenancy\Application\GroupAccess;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\TenancyTuples;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use LogicException;
use Symfony\Component\Uid\Ulid;

/**
 * The groups whose tuples a handler deleted, each followed by the tuples of the assignments of its roles; a sync is
 * refused.
 */
final class RecordedGroupAccess implements GroupAccess
{
    /** @var list<string> */
    private array $removed = [];

    public function removeNow(Principal $actor, Group $group, RoleAssignment ...$assignments): void
    {
        array_push($this->removed, (string) $group->id(), ...array_map(static fn(RoleAssignment $assignment): string => TenancyTuples::of($assignment)->toString(), array_values($assignments)));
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
