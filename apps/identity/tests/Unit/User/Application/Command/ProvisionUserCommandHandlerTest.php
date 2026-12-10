<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\User\Application\Command;

use GardenManager\Identity\Tests\Fixture\User\InMemoryUserRepository;
use GardenManager\Identity\User\Application\Command\ProvisionUserCommand;
use GardenManager\Identity\User\Application\Command\ProvisionUserCommandHandler;
use GardenManager\Identity\User\Application\UserPrincipal;
use GardenManager\Identity\User\Domain\Exception\NotAUser;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(ProvisionUserCommandHandler::class)]
#[CoversClass(UserPrincipal::class)]
final class ProvisionUserCommandHandlerTest extends TestCase
{
    public function testProvisionsTheRecordOfThePrincipal(): void
    {
        $users = new InMemoryUserRepository();
        $id = Uuid::v4();

        new ProvisionUserCommandHandler($users)(new ProvisionUserCommand(Principal::user($id), 'Alice Example', 'alice@example.com'));

        $user = $users->get($id);
        self::assertSame('Alice Example', $user->displayName());
        self::assertSame('alice@example.com', $user->email());
    }

    public function testAServicePrincipalHasNoUserRecord(): void
    {
        $this->expectException(NotAUser::class);

        new ProvisionUserCommandHandler(new InMemoryUserRepository())(new ProvisionUserCommand(Principal::service('audit'), null, null));
    }
}
