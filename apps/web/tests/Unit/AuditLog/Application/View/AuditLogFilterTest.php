<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\AuditLog\Application\View;

use DateTimeImmutable;
use GardenManager\Web\AuditLog\Application\View\AuditLogFilter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(AuditLogFilter::class)]
final class AuditLogFilterTest extends TestCase
{
    public function testTheParametersOfAUrlNameTheTimesInUtcWithoutAZoneAndTheQueryOfAuditInRfc3339(): void
    {
        $filter = new AuditLogFilter('user:41f00e5b-bb1e-517f-a24b-23cabd50aa4a', 'update', 'identity.tenant', '01JF3Q7X8Y9Z0A1B2C3D4E5F6G', new DateTimeImmutable('2026-12-16T11:00:00+01:00'), new DateTimeImmutable('2026-12-17T00:00:00Z'));

        self::assertSame([
            'actor' => 'user:41f00e5b-bb1e-517f-a24b-23cabd50aa4a',
            'action' => 'update',
            'resourceType' => 'identity.tenant',
            'resourceId' => '01JF3Q7X8Y9Z0A1B2C3D4E5F6G',
            'from' => '2026-12-16T10:00:00',
            'to' => '2026-12-17T00:00:00',
        ], $filter->parameters());
        self::assertSame(['from' => '2026-12-16T10:00:00Z', 'to' => '2026-12-17T00:00:00Z'], array_intersect_key($filter->query(), ['from' => true, 'to' => true]));
        self::assertEquals($filter, AuditLogFilter::fromParameters($filter->parameters()));
    }

    public function testParametersWithoutAValueOrThatNameNoFilterAndTimesThatAreNoneFilterNothing(): void
    {
        $filter = AuditLogFilter::fromParameters(['actor' => '', 'action' => ['create'], 'cursor' => 'c1', 'tenant' => '01JF3Q7X8Y9Z0A1B2C3D4E5F6G', 'from' => 'yesterday', 'to' => '2026-12-16T10:00:00Z']);

        self::assertSame([], $filter->parameters());
        self::assertSame(['kind' => 'change'], $filter->query(), 'The log shows its changes unless it is asked for more.');
    }

    /**
     * @param array<string, string> $parameters
     * @param array<string, string> $query
     */
    #[TestWith([['kind' => 'read'], ['kind' => 'read']])]
    #[TestWith([['kind' => 'all'], []])]
    #[TestWith([['action' => 'read'], ['action' => 'read']])]
    #[TestWith([['kind' => 'read', 'action' => 'update'], ['action' => 'update']])]
    public function testTheReadsShowOnDemandAndAnActionDecidesWithoutTheKind(array $parameters, array $query): void
    {
        $filter = AuditLogFilter::fromParameters($parameters);

        self::assertSame($query, $filter->query());
        self::assertSame($parameters, $filter->parameters());
        self::assertSame($filter->kind, $filter->withActor('service:identity')->kind);
        self::assertSame($filter->kind, $filter->withResource('identity.user', null)->kind);
    }

    public function testAnActorOrAResourceReplacesItsOwnFiltersOnly(): void
    {
        $filter = new AuditLogFilter('service:identity', 'update', from: new DateTimeImmutable('2026-12-16T10:00:00Z'));

        self::assertSame(['actor' => 'user:41f00e5b-bb1e-517f-a24b-23cabd50aa4a', 'action' => 'update', 'from' => '2026-12-16T10:00:00'], $filter->withActor('user:41f00e5b-bb1e-517f-a24b-23cabd50aa4a')->parameters());
        self::assertSame(
            ['actor' => 'service:identity', 'action' => 'update', 'resourceType' => 'identity.membership', 'resourceId' => '01JF3Q7X8Y9Z0A1B2C3D4E5FCP', 'from' => '2026-12-16T10:00:00'],
            $filter->withResource('identity.membership', '01JF3Q7X8Y9Z0A1B2C3D4E5FCP')->parameters(),
        );
    }
}
