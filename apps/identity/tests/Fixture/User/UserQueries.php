<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\User;

use GardenManager\Identity\User\Application\Query\GetCurrentUserQuery;
use GardenManager\Identity\User\Application\Query\GetCurrentUserQueryHandler;
use GardenManager\Identity\User\Application\Query\GetUserNameQuery;
use GardenManager\Identity\User\Application\Query\GetUserNameQueryHandler;
use GardenManager\Identity\User\Application\Query\GetUserReferenceQuery;
use GardenManager\Identity\User\Application\Query\GetUserReferenceQueryHandler;
use GardenManager\Identity\User\Application\Query\ListUserProfilesQuery;
use GardenManager\Identity\User\Application\Query\ListUserProfilesQueryHandler;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;

/**
 * A query bus that answers the queries of the User module from the users in memory, for the unit tests of the handlers
 * of other modules.
 */
final class UserQueries
{
    public static function of(InMemoryUserRepository $users): QueryBus
    {
        return new QueryBus(new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            GetCurrentUserQuery::class => [new GetCurrentUserQueryHandler($users)],
            GetUserNameQuery::class => [new GetUserNameQueryHandler($users)],
            GetUserReferenceQuery::class => [new GetUserReferenceQueryHandler($users)],
            ListUserProfilesQuery::class => [new ListUserProfilesQueryHandler($users)],
        ]))], unwrapExceptions: true));
    }
}
