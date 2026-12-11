<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Unit\OpenTelemetry;

use GardenManager\Platform\Observability\OpenTelemetry\DropUrlQuery;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use OpenTelemetry\SemConv\Attributes\UrlAttributes;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(DropUrlQuery::class)]
final class DropUrlQueryTest extends TestCase
{
    public function testTheExportedSpanHasNoQueryOrFragment(): void
    {
        $exporter = new InMemoryExporter();
        $tracerProvider = new TracerProvider([new DropUrlQuery(), new SimpleSpanProcessor($exporter)]);

        $tracerProvider->getTracer('test')->spanBuilder('GET')
            ->setAttribute(UrlAttributes::URL_FULL, 'https://app.gm.localtest.me/oidc/callback?code=secret&state=s#part')
            ->setAttribute(UrlAttributes::URL_QUERY, 'code=secret&state=s')
            ->setAttribute(UrlAttributes::URL_FRAGMENT, 'part')
            ->setAttribute(UrlAttributes::URL_PATH, '/oidc/callback')
            ->startSpan()
            ->end();

        $attributes = self::exported($exporter)->getAttributes();
        self::assertSame('https://app.gm.localtest.me/oidc/callback', $attributes->get(UrlAttributes::URL_FULL));
        self::assertSame('/oidc/callback', $attributes->get(UrlAttributes::URL_PATH));
        self::assertFalse($attributes->has(UrlAttributes::URL_QUERY));
        self::assertFalse($attributes->has(UrlAttributes::URL_FRAGMENT));
    }

    public function testAUrlSetAfterTheStartIsCoveredToo(): void
    {
        $exporter = new InMemoryExporter();
        $tracerProvider = new TracerProvider([new DropUrlQuery(), new SimpleSpanProcessor($exporter)]);

        $span = $tracerProvider->getTracer('test')->spanBuilder('GET')
            ->setAttribute(UrlAttributes::URL_FULL, 'v1/me')
            ->startSpan();
        $span->setAttribute(UrlAttributes::URL_FULL, 'https://api.gm.localtest.me/identity/v1/me?token=secret');
        $span->end();

        self::assertSame('https://api.gm.localtest.me/identity/v1/me', self::exported($exporter)->getAttributes()->get(UrlAttributes::URL_FULL));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function urls(): iterable
    {
        yield 'no query' => ['https://app.gm.localtest.me/', 'https://app.gm.localtest.me/'];
        yield 'an empty query' => ['https://app.gm.localtest.me/?', 'https://app.gm.localtest.me/'];
        yield 'a fragment only' => ['https://app.gm.localtest.me/a#b?c', 'https://app.gm.localtest.me/a'];
        yield 'a line break in the query' => ["https://app.gm.localtest.me/a?b=1\nc=2", 'https://app.gm.localtest.me/a'];
    }

    #[DataProvider('urls')]
    public function testCutsTheUrlBeforeTheQuery(string $url, string $expected): void
    {
        self::assertSame($expected, DropUrlQuery::withoutQuery($url));
    }

    private static function exported(InMemoryExporter $exporter): SpanDataInterface
    {
        $spans = $exporter->getSpans();
        self::assertCount(1, $spans);
        $span = $spans[0] ?? null;
        self::assertInstanceOf(SpanDataInterface::class, $span);

        return $span;
    }
}
