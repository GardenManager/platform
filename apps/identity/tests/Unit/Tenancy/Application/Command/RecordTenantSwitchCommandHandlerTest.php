<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\Command\RecordTenantSwitchCommand;
use GardenManager\Identity\Tenancy\Application\Command\RecordTenantSwitchCommandHandler;
use GardenManager\Identity\Tenancy\Application\TenantSwitchAudit;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Exception\NotAUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;

#[CoversClass(RecordTenantSwitchCommandHandler::class)]
final class RecordTenantSwitchCommandHandlerTest extends TestCase
{
    public function testAServicePrincipalEntersNoTenant(): void
    {
        $audit = $this->createMock(TenantSwitchAudit::class);
        $audit->expects(self::never())->method('entered');

        $this->expectException(NotAUser::class);

        new RecordTenantSwitchCommandHandler($audit)(new RecordTenantSwitchCommand(Principal::service('audit'), new Ulid()));
    }
}
