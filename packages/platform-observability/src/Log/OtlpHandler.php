<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Log;

use Monolog\Formatter\FormatterInterface;
use Monolog\Formatter\NormalizerFormatter;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Logs\Severity;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;

/**
 * Emits every record as an OpenTelemetry log record through the global logger provider, which Telemetry exports over
 * OTLP with the spans of the request. The channel is the instrumentation scope, the message the body; the SDK takes
 * the trace and the span from the current context, or from the record where no span is current, the tenant and the
 * principal become attributes, and the context and the remaining extra fields become map attributes.
 */
final class OtlpHandler extends AbstractProcessingHandler
{
    public function __construct(
        int|string|Level $level,
        private readonly HealthCheckRequests $healthChecks = new HealthCheckRequests(),
    ) {
        parent::__construct($level);
    }

    public function isHandling(LogRecord $record): bool
    {
        return parent::isHandling($record)
            && ($record->level->isHigherThan(Level::Notice) || !$this->healthChecks->isCurrent());
    }

    protected function write(LogRecord $record): void
    {
        $formatted = is_array($record->formatted) ? $record->formatted : [];
        $context = is_array($formatted['context'] ?? null) ? $formatted['context'] : [];
        $extra = is_array($formatted['extra'] ?? null) ? $formatted['extra'] : [];
        $attributes = [];
        foreach ([CorrelationProcessor::TENANT_ID, CorrelationProcessor::PRINCIPAL_ID] as $field) {
            if (is_string($extra[$field] ?? null)) {
                $attributes[$field] = $extra[$field];
            }
        }
        foreach (CorrelationProcessor::FIELDS as $field) {
            unset($extra[$field]);
        }
        if ([] !== $context) {
            $attributes['context'] = $context;
        }
        if ([] !== $extra) {
            $attributes['extra'] = $extra;
        }

        Globals::loggerProvider()->getLogger($record->channel)->logRecordBuilder()
            ->setContext(self::context($record))
            ->setTimestamp((int) $record->datetime->format('Uu') * 1000)
            ->setSeverityNumber(Severity::fromPsr3($record->level->toPsrLogLevel()))
            ->setSeverityText($record->level->getName())
            ->setBody($record->message)
            ->setAttributes($attributes)
            ->emit();
    }

    /**
     * The current context, or that of the trace the record names where no span is current, as in the code of a workflow.
     */
    private static function context(LogRecord $record): ContextInterface
    {
        $context = Context::getCurrent();
        [$traceId, $spanId] = [$record->extra[CorrelationProcessor::TRACE_ID] ?? null, $record->extra[CorrelationProcessor::SPAN_ID] ?? null];
        if (!is_string($traceId) || !is_string($spanId) || Span::getCurrent()->getContext()->isValid()) {
            return $context;
        }

        return Span::wrap(SpanContext::createFromRemoteParent($traceId, $spanId, TraceFlags::SAMPLED))->storeInContext($context);
    }

    protected function getDefaultFormatter(): FormatterInterface
    {
        return new NormalizerFormatter(JsonLineFormatter::DATE_FORMAT);
    }
}
