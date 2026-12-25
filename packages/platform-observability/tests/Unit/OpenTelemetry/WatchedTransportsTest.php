<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Unit\OpenTelemetry;

use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use GardenManager\Platform\Observability\OpenTelemetry\WatchedTransport;
use GardenManager\Platform\Observability\OpenTelemetry\WatchedTransports;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use OpenTelemetry\API\Globals;
use OpenTelemetry\SDK\Common\Export\Http\PsrTransportFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

#[CoversClass(WatchedTransports::class)]
#[CoversClass(WatchedTransport::class)]
#[CoversClass(Telemetry::class)]
final class WatchedTransportsTest extends TestCase
{
    protected function tearDown(): void
    {
        Telemetry::exportFailed(0.0);
    }

    #[TestWith([200, 0])]
    #[TestWith([400, 1])]
    public function testItTellsOfAnExportThatWasNotDelivered(int $status, int $expected): void
    {
        $failures = 0;
        $client = new readonly class ($status) implements ClientInterface {
            public function __construct(private int $status) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return new Response($this->status);
            }
        };
        $factory = new Psr17Factory();
        $transport = new WatchedTransports(new PsrTransportFactory($client, $factory, $factory), static function () use (&$failures): void {
            ++$failures;
        })->create('http://otel-collector:4318/v1/traces', 'application/x-protobuf');

        $sent = $transport->send('spans');

        self::assertSame($expected, $failures);
        self::assertSame('application/x-protobuf', $transport->contentType());
        self::assertTrue($transport->forceFlush());
        if (0 === $expected) {
            self::assertNull($sent->await());
        } else {
            $this->expectException(RuntimeException::class);
            $sent->await();
        }
    }

    public function testNothingIsExportedForAWhileAfterAFailedExport(): void
    {
        $spans = RecordedSpans::start();
        try {
            Globals::tracerProvider()->getTracer('test')->spanBuilder('run')->startSpan()->end();
            Telemetry::exportFailed(1_000.0);

            Telemetry::flushUnlessFailing(1_000.0 + Telemetry::PAUSE - 1);
            self::assertCount(0, $spans->spans());

            Telemetry::flushUnlessFailing(1_000.0 + Telemetry::PAUSE);
            self::assertCount(1, $spans->spans());

            Globals::tracerProvider()->getTracer('test')->spanBuilder('run')->startSpan()->end();
            Telemetry::flushUnlessFailing(1_000.0 + Telemetry::PAUSE);
            self::assertCount(2, $spans->spans());
        } finally {
            $spans->stop();
        }
    }
}
