<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Integration\Authorization;

use GardenManager\Platform\Authz\Testing\AuthorizationModel;
use GardenManager\Skeleton\Tests\Fixture\Authorization\DeclaredPermissions;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class DeclaredPermissionsTest extends TestCase
{
    public function testEveryPermissionThatAMessageRequiresIsARelationOfItsObjectInTheModel(): void
    {
        $messages = DeclaredPermissions::messages();

        self::assertNotSame([], $messages);
        self::assertSame([], AuthorizationModel::fromFile(dirname(__DIR__, 5) . '/contracts/authz/model.json')->undefinedPermissions($messages));
    }
}
