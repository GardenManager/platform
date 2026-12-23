<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Unit\AuditLog\Infrastructure\Messaging;

use GardenManager\Audit\AuditLog\Infrastructure\Messaging\AuthorizationObject;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Uid\Ulid;

#[CoversClass(AuthorizationObject::class)]
final class AuthorizationObjectTest extends TestCase
{
    public function testEveryTypeOfTheModelHasTheModuleThatDefinesIt(): void
    {
        $model = json_decode((string) file_get_contents(dirname(__DIR__, 7) . '/contracts/authz/model.json'), true, flags: JSON_THROW_ON_ERROR);
        $modules = [];
        foreach (is_array($model) && is_array($model['type_definitions'] ?? null) ? $model['type_definitions'] : throw new RuntimeException('The model has no types.') as $type) {
            self::assertIsArray($type);
            self::assertIsString($type['type'] ?? null);
            self::assertIsArray($type['metadata'] ?? null);
            self::assertIsString($type['metadata']['module'] ?? null);
            $modules[$type['type']] = $type['metadata']['module'];
        }
        ksort($modules);
        $known = AuthorizationObject::MODULES;
        ksort($known);

        self::assertSame($modules, $known);
    }

    public function testAnObjectIsTheResourceOfItsTypeInTheModuleThatDefinesIt(): void
    {
        $tenant = new Ulid();

        $object = AuthorizationObject::parse('tenant:' . $tenant);

        self::assertNotNull($object);
        self::assertSame('identity.tenant', $object->resourceType);
        self::assertSame($tenant->toRfc4122(), $object->resourceId->toRfc4122());
    }

    #[TestWith(['group'])]
    #[TestWith(['role'])]
    public function testAnObjectThatItsTenantScopesIsTheResourceOfItsOwnId(string $type): void
    {
        $id = new Ulid();

        $object = AuthorizationObject::parse(sprintf('%s:%s/%s', $type, new Ulid(), $id));

        self::assertNotNull($object);
        self::assertSame(['identity.' . $type, $id->toRfc4122()], [$object->resourceType, $object->resourceId->toRfc4122()]);
    }

    #[TestWith(['greenhouse:01KCD8MPQJBE4YJ8JPWBRPVT1Z'])]
    #[TestWith(['tenant:01kcd8mpqjbe4yj8jpwbrpvt1z'])]
    #[TestWith(['role:01KCD8MPQJBE4YJ8JPWBRPVT1Z'])]
    #[TestWith(['group:01KCD8MPQJBE4YJ8JPWBRPVT1Z'])]
    #[TestWith(['group:/01KCD8MPQJBE4YJ8JPWBRPVT1Z'])]
    #[TestWith(['group:01KCD8MPQJBE4YJ8JPWBRPVT1Z/01KCD8MPQJBE4YJ8JPWBRPVT1Z#member'])]
    #[TestWith(['tenant:01KCD8MPQJBE4YJ8JPWBRPVT1Z/01KCD8MPQJBE4YJ8JPWBRPVT1Z'])]
    #[TestWith(['user:41f00e5b-bb1e-517f-a24b-23cabd50aa4a'])]
    #[TestWith(['tenant'])]
    public function testAnObjectOfAnotherFormOrTypeIsNone(string $object): void
    {
        self::assertNull(AuthorizationObject::parse($object));
    }
}
