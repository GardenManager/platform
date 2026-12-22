<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Unit\Testing;

use GardenManager\Platform\Authz\Testing\AuthorizationModel;
use GardenManager\Platform\Authz\Tests\Fixture\Message\ManageMembersCommand;
use GardenManager\Platform\Authz\Tests\Fixture\Message\ViewTenantQuery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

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

    public function testListsTheRelationsOfAType(): void
    {
        $model = AuthorizationModel::fromFile(dirname(__DIR__, 2) . '/Fixture/model.json');

        self::assertSame(['admin', 'can_view_tenant', 'member', 'organization'], $model->relations('tenant'));
        self::assertSame([], $model->relations('user'));
        self::assertSame([], $model->relations('garden'));
    }

    public function testListsTheRelationsThatATupleMayGiveToASubject(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'model');
        self::assertIsString($file);
        try {
            file_put_contents($file, json_encode(['type_definitions' => [
                ['type' => 'user'],
                ['type' => 'tenant', 'relations' => array_fill_keys(['can_manage_roles', 'can_view_audit_log', 'can_manage_tenant', 'member'], ['this' => new stdClass()]), 'metadata' => ['relations' => [
                    'can_manage_roles' => ['directly_related_user_types' => [['type' => 'role', 'relation' => 'assignee']]],
                    'can_view_audit_log' => ['directly_related_user_types' => [['type' => 'user'], ['type' => 'role', 'relation' => 'assignee']]],
                    'can_manage_tenant' => new stdClass(),
                    'member' => ['directly_related_user_types' => [['type' => 'user'], ['type' => 'role']]],
                ]]],
            ]], JSON_THROW_ON_ERROR));
            $model = AuthorizationModel::fromFile($file);
        } finally {
            unlink($file);
        }

        self::assertSame(['can_manage_roles', 'can_view_audit_log'], $model->relationsOf('tenant', 'role#assignee'));
        self::assertSame(['can_view_audit_log', 'member'], $model->relationsOf('tenant', 'user'));
        self::assertSame([], $model->relationsOf('user', 'user'));
        self::assertSame([], $model->relationsOf('garden', 'user'));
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
