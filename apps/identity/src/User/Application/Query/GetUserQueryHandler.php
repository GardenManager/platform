<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Application\Query;

use GardenManager\Identity\User\Application\View\UserView;
use GardenManager\Identity\User\Domain\Persistence\UserRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetUserQueryHandler
{
    public function __construct(
        private UserRepository $users,
    ) {}

    public function __invoke(GetUserQuery $query): UserView
    {
        $user = $this->users->get($query->userId);

        return new UserView($user->principalId(), $user->displayName(), $user->email());
    }
}
