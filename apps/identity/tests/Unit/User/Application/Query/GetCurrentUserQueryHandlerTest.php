<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\User\Application\Query;

use GardenManager\Identity\Tests\Fixture\User\InMemoryUserRepository;
use GardenManager\Identity\User\Application\Query\GetCurrentUserQuery;
use GardenManager\Identity\User\Application\Query\GetCurrentUserQueryHandler;
use GardenManager\Identity\User\Domain\Exception\NotAUser;
use GardenManager\Identity\User\Domain\Exception\UserNotFound;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(GetCurrentUserQueryHandler::class)]
final class GetCurrentUserQueryHandlerTest extends TestCase
{
    public function testAnswersTheRecordOfThePrincipal(): void
    {
        $users = new InMemoryUserRepository();
        $id = Uuid::v4();
        $users->provision($id, null, 'alice@example.com');

        $view = new GetCurrentUserQueryHandler($users)(new GetCurrentUserQuery(Principal::user($id)));

        self::assertTrue($id->equals($view->principalId));
        self::assertNull($view->displayName);
        self::assertSame('alice@example.com', $view->email);
    }

    public function testAPrincipalWithoutARecordIsNotFound(): void
    {
        $this->expectException(UserNotFound::class);

        new GetCurrentUserQueryHandler(new InMemoryUserRepository())(new GetCurrentUserQuery(Principal::user(Uuid::v4())));
    }

    public function testAServicePrincipalHasNoUserRecord(): void
    {
        $this->expectException(NotAUser::class);

        new GetCurrentUserQueryHandler(new InMemoryUserRepository())(new GetCurrentUserQuery(Principal::service('audit')));
    }
}
