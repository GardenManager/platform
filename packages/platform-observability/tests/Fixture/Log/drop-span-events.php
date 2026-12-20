<?php

declare(strict_types=1);

// Ends a span with one event more than the SDK keeps, in a process without a kernel: php drop-span-events.php

use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$span = Telemetry::tracerProvider(new InMemoryExporter())->getTracer('drop-span-events')->spanBuilder('dropping')->startSpan();
for ($event = 0; $event <= 128; ++$event) {
    $span->addEvent('event ' . $event);
}
$span->end();
