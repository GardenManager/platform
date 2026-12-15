<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\AuditLog\Infrastructure\Presentation;

use DateTimeImmutable;
use GardenManager\Web\AuditLog\Infrastructure\Presentation\GrafanaTraceLinks;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GrafanaTraceLinks::class)]
final class GrafanaTraceLinksTest extends TestCase
{
    private const string TRACE = '4bf92f3577b34da6a3ce929d0e0e4736';

    public function testLinksToExploreWithTheTraceOfTheJaegerDataSourceInTheHoursAroundTheChange(): void
    {
        $url = new GrafanaTraceLinks('https://grafana.gm.localtest.me/', 'victoria-traces')->of(self::TRACE, new DateTimeImmutable('2026-12-16T10:00:00Z'));

        self::assertNotNull($url);
        self::assertStringStartsWith('https://grafana.gm.localtest.me/explore?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame('1', $query['schemaVersion'] ?? null);
        self::assertSame('1', $query['orgId'] ?? null);
        self::assertIsString($query['panes'] ?? null);
        self::assertSame(['trace' => [
            'datasource' => 'victoria-traces',
            'queries' => [['refId' => 'A', 'datasource' => ['uid' => 'victoria-traces'], 'queryType' => '', 'query' => self::TRACE]],
            'range' => ['from' => '1797411600000', 'to' => '1797418800000'],
        ]], json_decode($query['panes'], true, flags: JSON_THROW_ON_ERROR));
    }

    public function testWithoutAGrafanaOrADataSourceOrForAValueThatIsNoTraceIdThereIsNoLink(): void
    {
        $at = new DateTimeImmutable('2026-12-16T10:00:00Z');

        self::assertNull(new GrafanaTraceLinks('', 'victoria-traces')->of(self::TRACE, $at));
        self::assertNull(new GrafanaTraceLinks('https://grafana.test', '')->of(self::TRACE, $at));
        self::assertNull(new GrafanaTraceLinks('https://grafana.test', 'victoria-traces')->of('4BF92F3577B34DA6A3CE929D0E0E4736', $at));
        self::assertNull(new GrafanaTraceLinks('https://grafana.test', 'victoria-traces')->of('', $at));
    }
}
