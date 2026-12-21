<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\PHPStan;

use GardenManager\Platform\Cqrs\PHPStan\PermissionDeclarationRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @extends RuleTestCase<PermissionDeclarationRule>
 */
#[CoversClass(PermissionDeclarationRule::class)]
final class PermissionDeclarationRuleTest extends RuleTestCase
{
    public function testReportsMissingConflictingAndIncompleteDeclarations(): void
    {
        $fixture = 'GardenManager\Platform\Cqrs\Tests\Fixture\PHPStan\\';

        $this->analyse(array_map(static fn(string $class): string => __DIR__ . '/../../Fixture/PHPStan/' . $class . '.php', [
            'ManageMembersCommand',
            'CreateTenantCommand',
            'ReadSelfQuery',
            'ConstantReasonQuery',
            'UndeclaredQuery',
            'DoublyDeclaredCommand',
            'BlankReasonQuery',
            'UnnamedPermissionCommand',
            'MissingObjectCommand',
            'StringTenantCommand',
            'NotAMessage',
            'TenantScopedCommand',
            'GrantMembershipCommand',
            'AccessChangeQuery',
            'NumericAccessChangeCommand',
        ]), [
            [$fixture . 'UndeclaredQuery must declare #[RequiresPermission] or #[NoPermissionRequired].', 10],
            [$fixture . 'DoublyDeclaredCommand must carry exactly one permission declaration.', 13],
            ['#[NoPermissionRequired] on ' . $fixture . 'BlankReasonQuery needs a non-empty constant reason.', 11],
            ['#[RequiresPermission] on ' . $fixture . 'UnnamedPermissionCommand needs a constant permission such as can_manage_members.', 12],
            [$fixture . 'MissingObjectCommand requires can_manage_gardens on a garden, so it needs a public uid property $gardenId.', 12],
            [$fixture . 'StringTenantCommand requires can_manage_members on a tenant, so it needs a public uid property $tenantId.', 11],
            [$fixture . 'NotAMessage declares a permission but is neither a Command nor a Query.', 9],
            [$fixture . 'AccessChangeQuery is no Command, so it changes no access; only a command sets accessChange.', 12],
            ['#[RequiresPermission] on ' . $fixture . 'NumericAccessChangeCommand needs a constant accessChange, true or false.', 12],
        ]);
    }

    protected function getRule(): Rule
    {
        return new PermissionDeclarationRule();
    }
}
