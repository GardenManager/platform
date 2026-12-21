<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Unit\Testing;

use GardenManager\Platform\Authz\Testing\AuthorizationModel;
use GardenManager\Platform\Authz\Tests\Fixture\Message\ManageMembersCommand;
use GardenManager\Platform\Authz\Tests\Fixture\Message\ViewTenantQuery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(AuthorizationModel::class)]
final class AuthorizationModelTest extends TestCase
{
    public function testKnowsTheRelationsOfEachType(): void
    {
        $model = AuthorizationModel::fromFile(dirname(__DIR__, 2) . '/Fixture/model.json');

        self::assertTrue($model->defines('tenant', 'can_view_tenant'));
        self::assertTrue($model->defines('organization', 'admin'));
        self::assertFalse($model->defines('tenant', 'can_manage_members'));
        self::assertFalse($model->defines('garden', 'can_view_tenant'));
    }

    public function testNamesTheDeclaredPermissionsThatTheModelDoesNotDefine(): void
    {
        $model = AuthorizationModel::fromFile(dirname(__DIR__, 2) . '/Fixture/model.json');

        self::assertSame(
            [ManageMembersCommand::class . ' requires can_manage_members on tenant'],
            $model->undefinedPermissions([ViewTenantQuery::class, ManageMembersCommand::class]),
        );
    }

    public function testRefusesAFileWithoutAModel(): void
    {
        $this->expectException(RuntimeException::class);
        AuthorizationModel::fromFile(__FILE__);
    }
}
