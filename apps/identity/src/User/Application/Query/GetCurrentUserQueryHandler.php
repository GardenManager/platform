<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Application\Query;

use GardenManager\Identity\User\Application\UserPrincipal;
use GardenManager\Identity\User\Application\View\UserView;
use GardenManager\Identity\User\Domain\Persistence\UserRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetCurrentUserQueryHandler
{
    public function __construct(
        private UserRepository $users,
    ) {}

    public function __invoke(GetCurrentUserQuery $query): UserView
    {
        $user = $this->users->get(UserPrincipal::idOf($query->principal));

        return new UserView($user->principalId(), $user->displayName(), $user->email());
    }
}
