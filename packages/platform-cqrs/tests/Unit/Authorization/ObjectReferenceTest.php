<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\Authorization;

use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;

#[CoversClass(ObjectReference::class)]
final class ObjectReferenceTest extends TestCase
{
    public function testIsWrittenAsTypeAndId(): void
    {
        $id = new Ulid();

        self::assertSame('tenant:' . $id, (string) new ObjectReference('tenant', $id));
    }

    public function testRefusesATypeThatIsNotAnIdentifier(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ObjectReference('Tenant', new Ulid());
    }

    public function testEqualsComparesTypeAndId(): void
    {
        $id = new Ulid();

        self::assertTrue(new ObjectReference('tenant', $id)->equals(new ObjectReference('tenant', Ulid::fromString((string) $id))));
        self::assertFalse(new ObjectReference('tenant', $id)->equals(new ObjectReference('organization', $id)));
    }
}
