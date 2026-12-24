<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\User\Application\Command;

use GardenManager\Identity\User\Application\AuthenticationAudit;
use GardenManager\Identity\User\Application\Command\RecordLogoutCommand;
use GardenManager\Identity\User\Application\Command\RecordLogoutCommandHandler;
use GardenManager\Identity\User\Domain\Exception\NotAUser;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RecordLogoutCommandHandler::class)]
final class RecordLogoutCommandHandlerTest extends TestCase
{
    public function testAServicePrincipalHasNoSessionToEnd(): void
    {
        $audit = $this->createMock(AuthenticationAudit::class);
        $audit->expects(self::never())->method('loggedOut');

        $this->expectException(NotAUser::class);

        new RecordLogoutCommandHandler($audit)(new RecordLogoutCommand(Principal::service('audit')));
    }
}
