<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Application\Query;

use GardenManager\Identity\User\Application\View\UserNameView;
use GardenManager\Identity\User\Domain\Persistence\UserRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetUserNameQueryHandler
{
    public function __construct(
        private UserRepository $users,
    ) {}

    public function __invoke(GetUserNameQuery $query): UserNameView
    {
        $user = $this->users->get($query->userId);

        return new UserNameView($user->principalId(), $user->displayName());
    }
}
