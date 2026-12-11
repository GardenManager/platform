<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Unit\Log;

use DateTimeImmutable;
use GardenManager\Platform\Observability\Log\HealthCheckRequests;
use GardenManager\Platform\Observability\Log\OtlpHandler;
use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use GardenManager\Platform\Observability\Testing\RecordedLogs;
use Monolog\Level;
use Monolog\LogRecord;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Logs\Severity;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

#[CoversClass(OtlpHandler::class)]
#[CoversClass(RecordedLogs::class)]
final class OtlpHandlerTest extends TestCase
{
    private RecordedLogs $logs;

    protected function setUp(): void
    {
        $this->logs = RecordedLogs::start();
    }

    protected function tearDown(): void
    {
        $this->logs->stop();
    }

    public function testARecordBecomesALogRecordOfItsSpanWithTheTenantAndThePrincipalAsAttributes(): void
    {
        $tracerProvider = new TracerProvider();
        $scope = Configurator::create()->withTracerProvider($tracerProvider)->activate();
        $span = $tracerProvider->getTracer('test')->spanBuilder('GET')->startSpan();
        $spanScope = $span->storeInContext(Context::getCurrent())->activate();

        try {
            new OtlpHandler('info')->handle(new LogRecord(
                new DateTimeImmutable('2026-12-11T10:00:00.123456+00:00'),
                'security',
                Level::Notice,
                'Restarted the login.',
                ['route' => 'home_landing', 'nested' => ['depth' => 2]],
                ['trace_id' => $span->getContext()->getTraceId(), 'span_id' => $span->getContext()->getSpanId(), 'tenant_id' => null, 'principal_id' => 'fe217bf0-b015-58f6-9a73-8385a26fd1e8', 'other' => 'x'],
            ));
        } finally {
            $spanScope->detach();
            $span->end();
            $scope->detach();
        }
        Telemetry::endRequest();

        $records = $this->logs->records();
        self::assertCount(1, $records);
        $record = $records[0];
        self::assertSame('security', $record->getInstrumentationScope()->getName());
        self::assertSame('Restarted the login.', $record->getBody());
        self::assertSame(Severity::INFO2->value, $record->getSeverityNumber());
        self::assertSame('NOTICE', $record->getSeverityText());
        self::assertSame(1796983200123456000, $record->getTimestamp());
        self::assertSame($span->getContext()->getTraceId(), $record->getSpanContext()?->getTraceId());
        self::assertSame($span->getContext()->getSpanId(), $record->getSpanContext()->getSpanId());
        self::assertSame(
            ['principal_id' => 'fe217bf0-b015-58f6-9a73-8385a26fd1e8', 'context' => ['route' => 'home_landing', 'nested' => ['depth' => 2]], 'extra' => ['other' => 'x']],
            $record->getAttributes()->toArray(),
        );
    }

    public function testRecordsBelowTheLevelAndTheInfoOfHealthChecksAreLeftOut(): void
    {
        $requests = new RequestStack([Request::create('/health/live')]);
        $handler = new OtlpHandler('info', new HealthCheckRequests($requests));

        $handler->handle(new LogRecord(new DateTimeImmutable(), 'request', Level::Info, 'Matched route.'));
        $handler->handle(new LogRecord(new DateTimeImmutable(), 'app', Level::Error, 'The readiness check failed.'));
        Telemetry::endRequest();

        self::assertSame(['The readiness check failed.'], array_map(static fn($record): mixed => $record->getBody(), $this->logs->records()));
    }
}
