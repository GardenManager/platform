<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\OpenTelemetry;

use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use OpenTelemetry\SDK\Trace\LinkInterface;
use OpenTelemetry\SDK\Trace\SamplerInterface;
use OpenTelemetry\SDK\Trace\SamplingResult;
use OpenTelemetry\SemConv\Attributes\UrlAttributes;

/**
 * Records no request to the health endpoints of platform-api, which the container runtime calls every few seconds;
 * every other span is left to the sampler it wraps.
 */
final readonly class SkipHealthChecks implements SamplerInterface
{
    public const string PATH_PREFIX = '/health/';

    public function __construct(private SamplerInterface $sampler) {}

    /**
     * @param AttributesInterface<mixed, mixed> $attributes
     * @param list<LinkInterface>                $links
     */
    public function shouldSample(
        ContextInterface $parentContext,
        string $traceId,
        string $spanName,
        int $spanKind,
        AttributesInterface $attributes,
        array $links,
    ): SamplingResult {
        $path = $attributes->get(UrlAttributes::URL_PATH);
        if (SpanKind::KIND_SERVER === $spanKind && is_string($path) && str_starts_with($path, self::PATH_PREFIX)) {
            return new SamplingResult(SamplingResult::DROP);
        }

        return $this->sampler->shouldSample($parentContext, $traceId, $spanName, $spanKind, $attributes, $links);
    }

    public function getDescription(): string
    {
        return sprintf('SkipHealthChecks{%s}', $this->sampler->getDescription());
    }
}
