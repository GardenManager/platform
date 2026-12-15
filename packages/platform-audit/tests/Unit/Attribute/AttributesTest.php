<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Unit\Attribute;

use GardenManager\Platform\Audit\Attribute\Audited;
use GardenManager\Platform\Audit\Attribute\NotAudited;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(Audited::class)]
#[CoversClass(NotAudited::class)]
final class AttributesTest extends TestCase
{
    public function testAnAuditedEntityNamesItsResourceType(): void
    {
        self::assertSame('identity.tenant', new Audited('identity.tenant')->resourceType);
    }

    #[TestWith(['tenant'])]
    #[TestWith(['Identity.Tenant'])]
    #[TestWith(['identity.tenant.name'])]
    #[TestWith(['identity_x.tenant'])]
    public function testRefusesAResourceTypeOfAnotherForm(string $resourceType): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Audited($resourceType);
    }

    public function testAnEntityThatIsNotAuditedSaysWhy(): void
    {
        self::assertSame('Cell data.', new NotAudited('Cell data.')->reason);

        $this->expectException(InvalidArgumentException::class);
        new NotAudited(' ');
    }
}
