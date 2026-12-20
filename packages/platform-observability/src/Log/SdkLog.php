<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Log;

use GardenManager\PHPStan\WorkerState;
use GardenManager\Platform\Observability\Trace\CurrentSpanTraceContext;
use Monolog\Level;
use Monolog\Logger;
use Monolog\Processor\PsrLogMessageProcessor;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;

/**
 * The logger of the OpenTelemetry SDK's own lines, such as a failed export or dropped span events, which Telemetry
 * sets in LoggerHolder before it builds the SDK. A line goes to the logger of the opentelemetry channel of the kernel
 * booted last, which PlatformObservabilityBundle attaches, and before that or without a kernel to JSON lines of its
 * own, at LOG_LEVEL of the environment or info. Neither route emits over OTLP: a failed export would log again.
 */
#[WorkerState(reason: 'The logger of the booted kernel and the fallback serve every request of a worker.')]
final class SdkLog extends AbstractLogger
{
    public const string CHANNEL = 'opentelemetry';

    /** @var list<LoggerInterface> */
    private static array $attached = [];
    private static ?LoggerInterface $fallback = null;

    /**
     * Takes the lines until it is detached, or until another logger is attached and while that one is.
     */
    public static function attach(LoggerInterface $logger): void
    {
        self::$attached[] = $logger;
    }

    public static function detach(LoggerInterface $logger): void
    {
        $index = array_search($logger, self::$attached, true);
        if (is_int($index)) {
            array_splice(self::$attached, $index, 1);
        }
    }

    /**
     * @param mixed[] $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        (array_last(self::$attached) ?? self::fallback())->log($level, $message, $context);
    }

    private static function fallback(): LoggerInterface
    {
        return self::$fallback ??= new Logger(
            self::CHANNEL,
            [new JsonLinesHandler(self::level())],
            [
                new CorrelationProcessor(new CurrentSpanTraceContext(), new SecurityTokenPrincipalId(), new NoTenant()),
                new RedactingProcessor(),
                new PsrLogMessageProcessor(),
            ],
        );
    }

    private static function level(): Level
    {
        $name = $_SERVER['LOG_LEVEL'] ?? getenv('LOG_LEVEL');
        foreach (Level::cases() as $level) {
            if (is_string($name) && 0 === strcasecmp($level->getName(), $name)) {
                return $level;
            }
        }

        return Level::Info;
    }
}
