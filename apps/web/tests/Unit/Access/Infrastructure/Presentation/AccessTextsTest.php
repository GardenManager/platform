<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Access\Infrastructure\Presentation;

use DateTimeImmutable;
use GardenManager\Web\Access\Application\View\AssignedRole;
use GardenManager\Web\Access\Application\View\Invitation;
use GardenManager\Web\Access\Application\View\Member;
use GardenManager\Web\Access\Application\View\PermissionSource;
use GardenManager\Web\Access\Application\View\TenantMember;
use GardenManager\Web\Access\Infrastructure\Presentation\AccessTexts;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[CoversClass(AccessTexts::class)]
final class AccessTextsTest extends TestCase
{
    private const string CONTRACT = __DIR__ . '/../../../../../../../contracts/openapi/identity.json';

    public function testEveryPermissionAndDefaultRoleOfTheApiHasATextOfItsOwn(): void
    {
        self::assertSame($this->values('Role', 'permissions', 'items'), AccessTexts::ROLE_PERMISSIONS, 'The form of a role offers the permissions that identity takes.');
        foreach ($this->values('MyPermissions', 'permissions', 'items') as $permission) {
            self::assertMatchesRegularExpression('/^permission\.[a-z_]+\.label$/D', AccessTexts::permission($permission)->getMessage());
        }
        foreach (AccessTexts::ROLE_PERMISSIONS as $permission) {
            self::assertMatchesRegularExpression('/^permission\.[a-z_]+\.description$/D', AccessTexts::description($permission)->getMessage());
        }
        foreach ($this->values('Role', 'defaultRole') as $default) {
            self::assertSame('role.name.' . $default, AccessTexts::role(new AssignedRole(new Ulid(), null, $default))->getMessage());
        }
        foreach ($this->values('Invitation', 'status') as $status) {
            self::assertSame('invitation.status.' . $status, AccessTexts::invitationStatus(self::invitation($status))->getMessage());
        }
    }

    public function testWhatNobodyTranslatesShowsAsItIs(): void
    {
        $id = new Ulid();
        $verbatim = static fn(TranslatableMessage $text): array => [$text->getMessage(), $text->getParameters()];

        self::assertSame(['text.verbatim', ['text' => 'Greeters']], $verbatim(AccessTexts::role(new AssignedRole($id, 'Greeters', null))));
        self::assertSame(['text.verbatim', ['text' => 'gardener']], $verbatim(AccessTexts::role(new AssignedRole($id, null, 'gardener'))));
        self::assertSame(['text.verbatim', ['text' => (string) $id]], $verbatim(AccessTexts::role(new AssignedRole($id, null, null))));
        self::assertSame(['text.verbatim', ['text' => 'can_dig']], $verbatim(AccessTexts::permission('can_dig')));
        self::assertSame(['text.verbatim', ['text' => 'can_dig']], $verbatim(AccessTexts::description('can_dig')));
        self::assertSame(['text.verbatim', ['text' => 'guest']], $verbatim(AccessTexts::membership(new TenantMember(new Member(Uuid::v4(), null, null), 'guest'))));
        self::assertSame(['text.verbatim', ['text' => 'spade']], $verbatim(AccessTexts::source(new PermissionSource('spade'))));
        self::assertSame(['text.verbatim', ['text' => 'lost']], $verbatim(AccessTexts::invitationStatus(self::invitation('lost'))));
    }

    private static function invitation(string $status): Invitation
    {
        return new Invitation(new Ulid(), null, $status, new Member(Uuid::v4(), null, null), new DateTimeImmutable(), new DateTimeImmutable());
    }

    /**
     * @return non-empty-list<string> the values that a property of the schema takes in the OpenAPI document of identity
     */
    private function values(string $schema, string ...$property): array
    {
        $values = json_decode((string) file_get_contents(self::CONTRACT), true, flags: JSON_THROW_ON_ERROR);
        foreach (['components', 'schemas', $schema, 'properties', ...array_values($property), 'enum'] as $name) {
            self::assertIsArray($values);
            self::assertArrayHasKey($name, $values);
            $values = $values[$name];
        }
        self::assertIsArray($values);
        $texts = array_values(array_filter($values, is_string(...)));
        self::assertNotSame([], $texts);

        return $texts;
    }
}
