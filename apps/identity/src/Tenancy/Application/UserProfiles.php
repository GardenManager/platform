<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use Closure;
use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\User\Application\Query\ListUserProfilesQuery;
use GardenManager\Identity\User\Application\View\UserProfileView;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use Symfony\Component\Uid\Uuid;

/**
 * Puts the names and emails of the users to rows that name them, read from the User module in one query.
 */
final readonly class UserProfiles
{
    public function __construct(
        private QueryBus $queries,
    ) {}

    /**
     * @template R of Membership|GroupMember
     * @template V of object
     *
     * @param list<R>                         $rows
     * @param Closure(R, UserProfileView): V $view
     *
     * @return list<V>
     */
    public function attach(Principal $principal, array $rows, Closure $view): array
    {
        if ([] === $rows) {
            return [];
        }

        $profiles = $this->of($principal, array_map(static fn(Membership|GroupMember $row): Uuid => $row->userId(), $rows));

        return array_map(
            static fn(Membership|GroupMember $row): object => $view($row, $profiles[$row->userId()->toRfc4122()] ?? new UserProfileView($row->userId(), null, null)),
            $rows,
        );
    }

    /**
     * @param list<Uuid> $userIds
     *
     * @return array<string, UserProfileView> those of the users that have a record, by the principal id
     */
    public function of(Principal $principal, array $userIds): array
    {
        $profiles = [];
        foreach ([] === $userIds ? [] : $this->queries->ask(new ListUserProfilesQuery($principal, $userIds)) as $profile) {
            $profiles[$profile->principalId->toRfc4122()] = $profile;
        }

        return $profiles;
    }
}
