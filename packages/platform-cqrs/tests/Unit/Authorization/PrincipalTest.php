<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\Authorization;

use GardenManager\Platform\Cqrs\Authorization\Principal;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(Principal::class)]
final class PrincipalTest extends TestCase
{
    public function testAUserIsNamedByItsPrincipalId(): void
    {
        $id = Uuid::fromString('4f1c9e8a-2b3d-5e6f-8a9b-0c1d2e3f4a5b');

        self::assertSame('user:4f1c9e8a-2b3d-5e6f-8a9b-0c1d2e3f4a5b', (string) Principal::user($id));
    }

    public function testAServiceIsNamedByItsName(): void
    {
        self::assertSame('service:notification', (string) Principal::service('notification'));
    }

    public function testRefusesAServiceNameThatIsNotAnIdentifier(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Principal::service('Notification Service');
    }

    public function testAUserIdentifierNamesAUserOrAService(): void
    {
        $id = '4f1c9e8a-2b3d-5e6f-8a9b-0c1d2e3f4a5b';

        self::assertSame('user:' . $id, (string) Principal::ofUserIdentifier($id));
        self::assertSame('service:audit', (string) Principal::ofUserIdentifier('service:audit'));
        foreach (['', 'alice', 'audit', 'service:', 'service:Audit', "service:audit\n", 'user:' . $id] as $identifier) {
            self::assertNull(Principal::ofUserIdentifier($identifier), $identifier);
        }
    }

    public function testEqualsComparesTypeAndId(): void
    {
        $id = Uuid::v4();

        self::assertTrue(Principal::user($id)->equals(Principal::user(Uuid::fromString($id->toRfc4122()))));
        self::assertFalse(Principal::service('identity')->equals(Principal::service('audit')));
    }
}
