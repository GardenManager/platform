<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Application\Query;

use GardenManager\Identity\User\Application\View\UserReferenceView;
use GardenManager\Identity\User\Domain\Persistence\UserRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetUserReferenceQueryHandler
{
    public function __construct(
        private UserRepository $users,
    ) {}

    public function __invoke(GetUserReferenceQuery $query): UserReferenceView
    {
        return new UserReferenceView($this->users->get($query->userId)->principalId());
    }
}
