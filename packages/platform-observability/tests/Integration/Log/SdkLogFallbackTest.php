<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Integration\Log;

use GardenManager\Platform\Observability\Log\SdkLog;
use OpenTelemetry\SDK\Trace\Span;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The SDK's own lines of a process without a kernel, such as one that ends a span before a kernel boots.
 */
#[CoversClass(SdkLog::class)]
final class SdkLogFallbackTest extends TestCase
{
    private const array FIELDS = ['datetime', 'level', 'channel', 'message', 'trace_id', 'span_id', 'tenant_id', 'principal_id', 'context', 'extra'];

    public function testTheSdkWritesAJsonLineOfItsOwnAtItsLevel(): void
    {
        [$output, $errors] = self::dropSpanEvents(null);

        self::assertSame('', $output);
        $lines = explode("\n", rtrim($errors, "\n"));
        self::assertCount(1, $lines, $errors);
        $line = json_decode($lines[0], true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($line);
        self::assertSame(self::FIELDS, array_keys($line));
        self::assertSame([
            'level' => 'warning',
            'channel' => SdkLog::CHANNEL,
            'message' => 'Dropped span attributes, links or events',
            'trace_id' => null,
            'span_id' => null,
            'tenant_id' => null,
            'principal_id' => null,
        ], array_slice($line, 1, 7));
        $context = $line['context'] ?? null;
        self::assertIsArray($context);
        self::assertSame(1, $context['events'] ?? null);
        self::assertSame(Span::class, $context['source'] ?? null);
    }

    public function testLogLevelOfTheEnvironmentSetsTheLowestLevelWritten(): void
    {
        [$output, $errors] = self::dropSpanEvents('error');

        self::assertSame(['', ''], [$output, $errors]);
    }

    /**
     * @return array{string, string} the standard output and the standard error of the process
     */
    private static function dropSpanEvents(?string $logLevel): array
    {
        $environment = getenv();
        unset($environment['LOG_LEVEL'], $environment['OTEL_PHP_LOG_DESTINATION']);
        if (null !== $logLevel) {
            $environment['LOG_LEVEL'] = $logLevel;
        }
        $process = proc_open(
            ['php', dirname(__DIR__, 2) . '/Fixture/Log/drop-span-events.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment,
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1] ?? self::fail());
        $errors = stream_get_contents($pipes[2] ?? self::fail());
        self::assertSame(0, proc_close($process), (string) $errors);

        return [(string) $output, (string) $errors];
    }
}
