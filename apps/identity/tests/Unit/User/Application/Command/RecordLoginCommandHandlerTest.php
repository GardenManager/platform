<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\User\Application\Command;

use GardenManager\Identity\User\Application\AuthenticationAudit;
use GardenManager\Identity\User\Application\Command\RecordLoginCommand;
use GardenManager\Identity\User\Application\Command\RecordLoginCommandHandler;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Exception\NotAUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RecordLoginCommandHandler::class)]
final class RecordLoginCommandHandlerTest extends TestCase
{
    public function testAServicePrincipalHasNoLogin(): void
    {
        $audit = $this->createMock(AuthenticationAudit::class);
        $audit->expects(self::never())->method('loggedIn');

        $this->expectException(NotAUser::class);

        new RecordLoginCommandHandler($audit)(new RecordLoginCommand(Principal::service('audit')));
    }
}
