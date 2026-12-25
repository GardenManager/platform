<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\OpenTelemetry;

use OpenTelemetry\API\Trace\SpanContextInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use OpenTelemetry\SDK\Common\Instrumentation\InstrumentationScopeInterface;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\Event;
use OpenTelemetry\SDK\Trace\EventInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\StatusData;
use OpenTelemetry\SDK\Trace\StatusDataInterface;
use OpenTelemetry\SemConv\Attributes\ExceptionAttributes;

/**
 * A span whose exception events have lost the message and the stack trace, and whose status names the class of an
 * exception where it held its message.
 */
final readonly class SpanWithExceptionTypes implements SpanDataInterface
{
    /** @var list<EventInterface> */
    private array $events;
    private StatusDataInterface $status;

    public function __construct(private SpanDataInterface $span)
    {
        $status = $span->getStatus();
        $events = [];
        foreach ($span->getEvents() as $event) {
            $attributes = $event->getAttributes()->toArray();
            $type = $attributes[ExceptionAttributes::EXCEPTION_TYPE] ?? null;
            if (is_string($type) && StatusCode::STATUS_ERROR === $status->getCode() && $status->getDescription() === ($attributes[ExceptionAttributes::EXCEPTION_MESSAGE] ?? null)) {
                $status = StatusData::create(StatusCode::STATUS_ERROR, $type);
            }
            unset($attributes[ExceptionAttributes::EXCEPTION_MESSAGE], $attributes[ExceptionAttributes::EXCEPTION_STACKTRACE]);
            $events[] = new Event($event->getName(), $event->getEpochNanos(), Attributes::create($attributes));
        }
        $this->status = $status;
        $this->events = $events;
    }

    public function getEvents(): array
    {
        return $this->events;
    }

    public function getStatus(): StatusDataInterface
    {
        return $this->status;
    }

    public function getName(): string
    {
        return $this->span->getName();
    }

    public function getKind(): int
    {
        return $this->span->getKind();
    }

    public function getContext(): SpanContextInterface
    {
        return $this->span->getContext();
    }

    public function getParentContext(): SpanContextInterface
    {
        return $this->span->getParentContext();
    }

    public function getTraceId(): string
    {
        return $this->span->getTraceId();
    }

    public function getSpanId(): string
    {
        return $this->span->getSpanId();
    }

    public function getParentSpanId(): string
    {
        return $this->span->getParentSpanId();
    }

    public function getStartEpochNanos(): int
    {
        return $this->span->getStartEpochNanos();
    }

    /**
     * @return AttributesInterface<array-key, mixed>
     */
    public function getAttributes(): AttributesInterface
    {
        return $this->span->getAttributes();
    }

    public function getLinks(): array
    {
        return $this->span->getLinks();
    }

    public function getEndEpochNanos(): int
    {
        return $this->span->getEndEpochNanos();
    }

    public function hasEnded(): bool
    {
        return $this->span->hasEnded();
    }

    public function getInstrumentationScope(): InstrumentationScopeInterface
    {
        return $this->span->getInstrumentationScope();
    }

    public function getResource(): ResourceInfo
    {
        return $this->span->getResource();
    }

    public function getTotalDroppedEvents(): int
    {
        return $this->span->getTotalDroppedEvents();
    }

    public function getTotalDroppedLinks(): int
    {
        return $this->span->getTotalDroppedLinks();
    }
}
