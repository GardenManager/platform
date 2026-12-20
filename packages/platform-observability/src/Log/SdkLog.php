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
 * sets in LoggerHolder before it builds the SDK. A line goes to the logger of the opentelemetry channel of the booted
 * kernel, which PlatformObservabilityBundle attaches, and before that or without a kernel to JSON lines of its own,
 * at LOG_LEVEL of the environment or info. Neither route emits over OTLP: a failed export would log again.
 */
#[WorkerState(reason: 'The logger of the booted kernel and the fallback serve every request of a worker.')]
final class SdkLog extends AbstractLogger
{
    public const string CHANNEL = 'opentelemetry';

    private static ?LoggerInterface $attached = null;
    private static ?LoggerInterface $fallback = null;

    public static function attach(LoggerInterface $logger): void
    {
        self::$attached = $logger;
    }

    /**
     * Goes back to the fallback, unless another logger was attached since.
     */
    public static function detach(LoggerInterface $logger): void
    {
        if (self::$attached === $logger) {
            self::$attached = null;
        }
    }

    /**
     * @param mixed[] $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        (self::$attached ?? self::fallback())->log($level, $message, $context);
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
