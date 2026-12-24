<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Unit\Audit;

use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\RouteAudit;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(RouteAudit::class)]
final class RouteAuditTest extends TestCase
{
    /**
     * @param list<string> $filters
     */
    #[TestWith([AuditClassification::SensitiveRead, null, null, [], null])]
    #[TestWith([AuditClassification::StandardRead, 'plant', null, [], null])]
    #[TestWith([AuditClassification::StandardRead, 'garden.plant', null, [], 'A reason.'])]
    #[TestWith([AuditClassification::Write, 'garden.plant', null, [], null])]
    #[TestWith([AuditClassification::Write, null, 'id', [], null])]
    #[TestWith([AuditClassification::Write, null, null, ['bed'], null])]
    #[TestWith([AuditClassification::NotAudited, null, null, [], null])]
    #[TestWith([AuditClassification::NotAudited, null, null, [], ' '])]
    public function testAClassificationHasExactlyWhatItNeeds(AuditClassification $classification, ?string $resource, ?string $id, array $filters, ?string $reason): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RouteAudit($classification, $resource, $id, $filters, $reason);
    }
}
