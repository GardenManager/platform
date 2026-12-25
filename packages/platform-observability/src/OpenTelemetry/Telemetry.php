<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\OpenTelemetry;

use GardenManager\PHPStan\WorkerState;
use GardenManager\Platform\Observability\Log\SdkLog;
use Http\Client\Curl\Client;
use InvalidArgumentException;
use Nyholm\Psr7\Factory\Psr17Factory;
use OpenTelemetry\API\Behavior\Internal\Logging;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\LoggerHolder;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextStorageScopeInterface;
use OpenTelemetry\Contrib\Otlp\LogsExporterFactory;
use OpenTelemetry\Contrib\Otlp\MetricExporterFactory;
use OpenTelemetry\Contrib\Otlp\SpanExporterFactory;
use OpenTelemetry\SDK\Common\Configuration\Configuration;
use OpenTelemetry\SDK\Common\Configuration\Variables;
use OpenTelemetry\SDK\Common\Export\Http\PsrTransportFactory;
use OpenTelemetry\SDK\Common\Export\TransportFactoryInterface;
use OpenTelemetry\SDK\Common\InstrumentationScope\Configurator;
use OpenTelemetry\SDK\Logs\Exporter\NoopExporter;
use OpenTelemetry\SDK\Logs\LoggerProvider;
use OpenTelemetry\SDK\Logs\LoggerProviderInterface;
use OpenTelemetry\SDK\Logs\LogRecordExporterInterface;
use OpenTelemetry\SDK\Logs\LogRecordProcessorFactory;
use OpenTelemetry\SDK\Metrics\MeterProvider;
use OpenTelemetry\SDK\Metrics\MeterProviderInterface;
use OpenTelemetry\SDK\Metrics\MetricExporter\NoopMetricExporter;
use OpenTelemetry\SDK\Metrics\MetricExporterInterface;
use OpenTelemetry\SDK\Metrics\MetricReader\ExportingReader;
use OpenTelemetry\SDK\Propagation\PropagatorFactory;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;
use OpenTelemetry\SDK\Sdk;
use OpenTelemetry\SDK\Trace\SamplerFactory;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use OpenTelemetry\SDK\Trace\SpanProcessorFactory;
use OpenTelemetry\SDK\Trace\TracerProvider;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;
use Symfony\Component\HttpKernel\Kernel;
use Throwable;

use function OpenTelemetry\Instrumentation\hook;

/**
 * Sets up tracing, logs and metrics from the OTEL_* environment when the package is autoloaded, before the first
 * request, unless OTEL_SDK_DISABLED is set: the instrumentation of opentelemetry-auto-symfony then records each request
 * and the HTTP calls it makes, and the OtlpHandler of the logs emits through the logger provider. When the kernel has
 * terminated a request, which in FrankenPHP worker mode is after the response was sent, or when handling it threw, the
 * scopes the request left attached are detached and its spans, log records and metrics are exported over OTLP, so that
 * nothing reaches the next request of the worker. A long-running command exports with flush(). The SDK's own lines,
 * such as a failed export, go to SdkLog.
 */
#[WorkerState(reason: 'Kernel hooks track nesting and detach request scopes at termination or failure; the time of a failed export outlives a task on purpose.')]
final class Telemetry
{
    /** Seconds without an export of flushUnlessFailing() after one that failed. */
    public const int PAUSE = 30;

    /** The SAPI of a worker that serves requests; its console commands run on cli. */
    private const string REQUEST_SAPI = 'frankenphp';

    private static bool $registered = false;
    private static int $handling = 0;
    private static bool $inRequest = false;
    private static ?ContextStorageScopeInterface $outerScope = null;
    /** microtime(true) of the last export that failed */
    private static ?float $failedAt = null;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;
        LoggerHolder::set(new SdkLog());
        // The SDK's autoloader, which Composer loads first, may have created the log writer of the thread already.
        Logging::reset();
        if (!Sdk::isDisabled()) {
            Sdk::builder()
                ->setTracerProvider(self::tracerProvider(self::spanExporter()))
                ->setLoggerProvider(self::loggerProvider(self::logExporter()))
                ->setMeterProvider(self::meterProvider(self::metricExporter()))
                ->setPropagator(new PropagatorFactory()->create())
                ->setAutoShutdown(true)
                ->buildAndRegisterGlobal();
        }
        if (!extension_loaded('opentelemetry')) {
            return;
        }
        hook(
            Kernel::class,
            'handle',
            pre: static function (): void {
                self::handleStarted();
            },
            /** @param array<mixed> $params */
            post: static function (Kernel $kernel, array $params, mixed $response, ?Throwable $exception): void {
                self::handleReturned($exception);
            },
        );
        hook(Kernel::class, 'terminate', post: static function (): void {
            self::endRequest();
        });
    }

    /**
     * The tracer provider of the environment: it records no request to a health endpoint, leaves the query out of
     * URLs and everything but the class out of exceptions, and passes the spans to the exporter in batches.
     */
    public static function tracerProvider(SpanExporterInterface $exporter): TracerProviderInterface
    {
        return new TracerProvider(
            [new DropUrlQuery(), new SpanProcessorFactory()->create(new ExceptionTypesOnly($exporter))],
            new SkipHealthChecks(new SamplerFactory()->create()),
            ResourceInfoFactory::defaultResource(),
            idGenerator: new PresetSpanId(),
            configurator: Configurator::tracer(),
        );
    }

    /**
     * The logger provider of the environment: it passes the log records to the exporter in batches.
     */
    public static function loggerProvider(LogRecordExporterInterface $exporter): LoggerProviderInterface
    {
        return LoggerProvider::builder()
            ->addLogRecordProcessor(new LogRecordProcessorFactory()->create($exporter))
            ->setResource(ResourceInfoFactory::defaultResource())
            ->build();
    }

    /**
     * The meter provider of the environment: it exports the current values of its instruments when flushed.
     */
    public static function meterProvider(MetricExporterInterface $exporter): MeterProviderInterface
    {
        return MeterProvider::builder()
            ->addReader(new ExportingReader($exporter))
            ->setResource(ResourceInfoFactory::defaultResource())
            ->build();
    }

    /**
     * Called when Kernel::handle() starts; a nested call belongs to the request of the outermost one.
     */
    public static function handleStarted(): void
    {
        if (0 === self::$handling++) {
            self::startRequest();
        }
    }

    /**
     * Called when Kernel::handle() returns or throws. The worker runner terminates the kernel only after a response,
     * so an outermost call that throws ends the request here.
     */
    public static function handleReturned(?Throwable $exception): void
    {
        if (0 === --self::$handling && null !== $exception) {
            self::endRequest();
        }
    }

    /**
     * Marks the start of a request: the scope attached at this point, such as the one of the SDK, belongs to the
     * caller and outlives the request.
     */
    public static function startRequest(): void
    {
        if (self::$inRequest) {
            return;
        }
        self::$inRequest = true;
        self::$outerScope = Context::storage()->scope();
    }

    /**
     * Detaches the scopes the request left attached and exports its spans, log records and metrics.
     */
    public static function endRequest(): void
    {
        if (self::$inRequest) {
            $storage = Context::storage();
            while (null !== ($scope = $storage->scope()) && $scope !== self::$outerScope) {
                $scope->detach();
            }
            self::$inRequest = false;
            self::$outerScope = null;
        }

        self::flush();
    }

    /**
     * Exports the spans, log records and metrics recorded so far; also for a command that runs longer than a request.
     */
    public static function flush(): void
    {
        $tracerProvider = Globals::tracerProvider();
        if ($tracerProvider instanceof TracerProviderInterface) {
            $tracerProvider->forceFlush();
        }
        $loggerProvider = Globals::loggerProvider();
        if ($loggerProvider instanceof LoggerProviderInterface) {
            $loggerProvider->forceFlush();
        }
        $meterProvider = Globals::meterProvider();
        if ($meterProvider instanceof MeterProviderInterface) {
            $meterProvider->forceFlush();
        }
    }

    /**
     * Exports like flush(), but nothing within PAUSE seconds after an export that failed: a process that flushes after
     * each task would otherwise wait for an unreachable Collector after each. What is recorded meanwhile waits in the
     * queues of the SDK, which drop what exceeds them.
     */
    public static function flushUnlessFailing(?float $now = null): void
    {
        $now ??= microtime(true);
        if (null !== self::$failedAt && $now - self::$failedAt < self::PAUSE) {
            return;
        }
        self::$failedAt = null;
        foreach ([Globals::tracerProvider(), Globals::loggerProvider(), Globals::meterProvider()] as $provider) {
            if ($provider instanceof TracerProviderInterface || $provider instanceof LoggerProviderInterface || $provider instanceof MeterProviderInterface) {
                $provider->forceFlush();
            }
            if (self::exportHasFailed()) {
                return;
            }
        }
    }

    /**
     * Notes that an export failed, for flushUnlessFailing().
     */
    public static function exportFailed(?float $now = null): void
    {
        self::$failedAt = $now ?? microtime(true);
    }

    /** @phpstan-impure */
    private static function exportHasFailed(): bool
    {
        return null !== self::$failedAt;
    }

    private static function spanExporter(): SpanExporterInterface
    {
        return new SpanExporterFactory(self::transportFactory())->create();
    }

    /**
     * The exporter of OTEL_LOGS_EXPORTER: otlp, the default, or none.
     *
     * @throws InvalidArgumentException for any other value
     *
     * @phpstan-impure
     */
    public static function logExporter(): LogRecordExporterInterface
    {
        $exporters = Configuration::getList(Variables::OTEL_LOGS_EXPORTER);

        return match ($exporters) {
            ['otlp'] => new LogsExporterFactory(self::transportFactory())->create(),
            ['none'] => new NoopExporter(),
            default => throw new InvalidArgumentException(sprintf('OTEL_LOGS_EXPORTER is "%s"; it must be otlp or none.', implode(',', $exporters))),
        };
    }

    /**
     * The exporter of OTEL_METRICS_EXPORTER: otlp, the default, or none. A worker that serves requests exports deltas,
     * a console command what OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE names, cumulative values by default.
     *
     * @throws InvalidArgumentException for any other value
     *
     * @phpstan-impure
     */
    public static function metricExporter(string $sapi = \PHP_SAPI): MetricExporterInterface
    {
        $exporters = Configuration::getList(Variables::OTEL_METRICS_EXPORTER);
        $exporter = match ($exporters) {
            ['otlp'] => new MetricExporterFactory(self::transportFactory())->create(),
            ['none'] => new NoopMetricExporter(),
            default => throw new InvalidArgumentException(sprintf('OTEL_METRICS_EXPORTER is "%s"; it must be otlp or none.', implode(',', $exporters))),
        };

        return self::REQUEST_SAPI === $sapi ? new DeltaMetricExporter($exporter) : $exporter;
    }

    /**
     * OTLP to the endpoint of the environment, through a cURL client that no instrumentation records.
     */
    private static function transportFactory(): TransportFactoryInterface
    {
        $timeout = Configuration::getInt(Variables::OTEL_EXPORTER_OTLP_TIMEOUT);
        $factory = new Psr17Factory();
        $client = new Client($factory, $factory, [
            \CURLOPT_CONNECTTIMEOUT_MS => $timeout,
            \CURLOPT_TIMEOUT_MS => $timeout,
        ]);

        return new WatchedTransports(new PsrTransportFactory($client, $factory, $factory), static function (): void {
            self::exportFailed();
        });
    }
}
