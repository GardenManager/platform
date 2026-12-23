<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Application\Query;

use GardenManager\Identity\User\Application\View\UserProfileView;
use GardenManager\Identity\User\Domain\Entity\User;
use GardenManager\Identity\User\Domain\Persistence\UserRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListUserProfilesQueryHandler
{
    public function __construct(
        private UserRepository $users,
    ) {}

    /**
     * @return list<UserProfileView>
     */
    public function __invoke(ListUserProfilesQuery $query): array
    {
        return array_map(
            static fn(User $user): UserProfileView => new UserProfileView($user->principalId(), $user->displayName(), $user->email()),
            $this->users->ofIds($query->userIds),
        );
    }
}
