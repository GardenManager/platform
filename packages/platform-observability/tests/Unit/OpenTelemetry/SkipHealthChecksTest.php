<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Unit\OpenTelemetry;

use GardenManager\Platform\Observability\OpenTelemetry\SkipHealthChecks;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOnSampler;
use OpenTelemetry\SDK\Trace\SamplingResult;
use OpenTelemetry\SemConv\Attributes\UrlAttributes;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(SkipHealthChecks::class)]
final class SkipHealthChecksTest extends TestCase
{
    /**
     * @return iterable<string, array{int, string|null, int}>
     */
    public static function spans(): iterable
    {
        yield 'a request to a health endpoint' => [SpanKind::KIND_SERVER, '/health/live', SamplingResult::DROP];
        yield 'a request to the readiness endpoint' => [SpanKind::KIND_SERVER, '/health/ready', SamplingResult::DROP];
        yield 'another request' => [SpanKind::KIND_SERVER, '/v1/me', SamplingResult::RECORD_AND_SAMPLE];
        yield 'a path that only starts like one' => [SpanKind::KIND_SERVER, '/healthy', SamplingResult::RECORD_AND_SAMPLE];
        yield 'a request without a path' => [SpanKind::KIND_SERVER, null, SamplingResult::RECORD_AND_SAMPLE];
        yield 'a call to a health endpoint' => [SpanKind::KIND_CLIENT, '/health/live', SamplingResult::RECORD_AND_SAMPLE];
    }

    #[DataProvider('spans')]
    public function testDropsOnlyTheRequestsToTheHealthEndpoints(int $kind, ?string $path, int $decision): void
    {
        $sampler = new SkipHealthChecks(new AlwaysOnSampler());
        $attributes = Attributes::create(null === $path ? [] : [UrlAttributes::URL_PATH => $path]);

        $result = $sampler->shouldSample(Context::getCurrent(), '4bf92f3577b34da6a3ce929d0e0e4736', 'GET', $kind, $attributes, []);

        self::assertSame($decision, $result->getDecision());
    }

    public function testNamesTheSamplerItWraps(): void
    {
        self::assertSame('SkipHealthChecks{AlwaysOnSampler}', new SkipHealthChecks(new AlwaysOnSampler())->getDescription());
    }
}
