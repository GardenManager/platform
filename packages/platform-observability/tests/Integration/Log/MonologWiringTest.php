<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Integration\Log;

use GardenManager\Platform\Observability\Log\CorrelationProcessor;
use GardenManager\Platform\Observability\Log\JsonLinesHandler;
use GardenManager\Platform\Observability\Log\OtlpHandler;
use GardenManager\Platform\Observability\Log\RedactingProcessor;
use GardenManager\Platform\Observability\Log\SdkLog;
use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use GardenManager\Platform\Observability\PlatformObservabilityBundle;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Observability\Testing\RecordedLogs;
use Http\Client\Curl\Client;
use Nyholm\Psr7\Factory\Psr17Factory;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\Contrib\Otlp\ContentTypes;
use OpenTelemetry\Contrib\Otlp\LogsExporter;
use OpenTelemetry\SDK\Common\Export\Http\PsrTransportFactory;
use OpenTelemetry\SDK\Logs\ReadableLogRecord;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\MonologBundle\MonologBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * The logs of an application that registers MonologBundle and this bundle, in the test environment.
 */
#[CoversClass(PlatformObservabilityBundle::class)]
#[CoversClass(JsonLinesHandler::class)]
#[CoversClass(OtlpHandler::class)]
#[CoversClass(CorrelationProcessor::class)]
#[CoversClass(RedactingProcessor::class)]
#[CoversClass(CapturedLog::class)]
#[CoversClass(SdkLog::class)]
final class MonologWiringTest extends TestCase
{
    private const string JWT = 'eyJhbGciOiJSUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiJhbGljZSJ9.c2lnbmF0dXJlLW9mLXRoZS10b2tlbg';
    private const string PRINCIPAL_ID = 'fe217bf0-b015-58f6-9a73-8385a26fd1e8';

    protected function setUp(): void
    {
        CapturedLog::clear();
    }

    public function testEveryChannelButEventWritesJsonLinesWithTheFourFieldsAndNoCredential(): void
    {
        $container = $this->container();
        $tokens = $container->get('test.token_storage');
        self::assertInstanceOf(TokenStorage::class, $tokens);
        $logger = $container->get('test.logger');
        self::assertInstanceOf(LoggerInterface::class, $logger);
        $security = $container->get('test.logger.security');
        self::assertInstanceOf(LoggerInterface::class, $security);
        $events = $container->get('test.logger.event');
        self::assertInstanceOf(LoggerInterface::class, $events);

        $logger->debug('Before the login {token}.', ['token' => self::JWT]);
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser(self::PRINCIPAL_ID, null), 'main'));
        $security->info('Refused {header}.', ['header' => 'Bearer ' . self::JWT, 'headers' => ['authorization' => 'Bearer x']]);
        $events->debug('Notified event.');

        self::assertStringNotContainsString(self::JWT, CapturedLog::output());
        $records = CapturedLog::records();
        self::assertCount(2, $records);
        [$before, $after] = $records;
        self::assertSame(['app', 'debug', 'Before the login [redacted].', null], self::fields($before, 'channel', 'level', 'message', 'principal_id'));
        self::assertSame(['security', 'info', 'Refused Bearer [redacted].', self::PRINCIPAL_ID], self::fields($after, 'channel', 'level', 'message', 'principal_id'));
        self::assertSame([['header' => 'Bearer [redacted]', 'headers' => ['authorization' => '[redacted]']]], self::fields($after, 'context'));
        foreach ($records as $record) {
            foreach (['trace_id', 'span_id', 'tenant_id', 'principal_id'] as $field) {
                self::assertArrayHasKey($field, $record);
            }
        }
    }

    public function testAPlaceholderTakesTheRedactedValueOfItsKey(): void
    {
        $logger = $this->container()->get('test.logger');
        self::assertInstanceOf(LoggerInterface::class, $logger);

        $logger->info('Signed in with {password} and {client_secret}.', ['password' => 'hunter2', 'client_secret' => 'web-secret']);

        self::assertSame(['Signed in with [redacted] and [redacted].'], CapturedLog::messages());
        self::assertStringNotContainsString('hunter2', CapturedLog::output());
        self::assertStringNotContainsString('web-secret', CapturedLog::output());
    }

    public function testLogLevelSetsTheLowestLevelWritten(): void
    {
        $_SERVER['LOG_LEVEL'] = 'warning';

        try {
            $logger = $this->container()->get('test.logger');
            self::assertInstanceOf(LoggerInterface::class, $logger);
            $logger->info('Left out.');
            $logger->warning('Written.');
        } finally {
            unset($_SERVER['LOG_LEVEL']);
        }

        self::assertSame(['Written.'], array_column(CapturedLog::records(), 'message'));
    }

    public function testTheBootedKernelWritesTheSdkLinesAsJsonLinesOfTheirChannelButNotOverOtlp(): void
    {
        $logs = RecordedLogs::start();
        $container = $this->container();
        $bundle = self::boot($container);
        try {
            $logger = $container->get('test.logger');
            self::assertInstanceOf(LoggerInterface::class, $logger);
            self::dropSpanEvents();
            $logger->info('Logged by the application.');
            Telemetry::flush();
        } finally {
            $bundle->shutdown();
            $logs->stop();
        }

        $records = CapturedLog::records();
        self::assertSame([
            [SdkLog::CHANNEL, 'warning', 'Dropped span attributes, links or events'],
            ['app', 'info', 'Logged by the application.'],
        ], array_map(static fn(array $record): array => self::fields($record, 'channel', 'level', 'message'), $records));
        self::assertSame(['events' => 1], array_intersect_key((array) ($records[0]['context'] ?? []), ['events' => true]));
        self::assertSame(['Logged by the application.'], array_map(static fn(ReadableLogRecord $record): mixed => $record->getBody(), $logs->records()));
    }

    public function testAFailedExportOfTheLogsIsOneJsonLineThatIsNotExportedAgain(): void
    {
        $scope = Configurator::create()->withLoggerProvider(Telemetry::loggerProvider(self::unreachableExporter()))->activate();
        $container = $this->container();
        $bundle = self::boot($container);
        try {
            $logger = $container->get('test.logger');
            self::assertInstanceOf(LoggerInterface::class, $logger);
            $logger->info('Logged by the application.');
            Telemetry::flush();
            Telemetry::flush();
        } finally {
            $bundle->shutdown();
            $scope->detach();
        }

        self::assertSame([
            ['app', 'info', 'Logged by the application.'],
            [SdkLog::CHANNEL, 'error', 'Export failure'],
        ], array_map(static fn(array $record): array => self::fields($record, 'channel', 'level', 'message'), CapturedLog::records()));
    }

    private static function boot(ContainerBuilder $container): PlatformObservabilityBundle
    {
        $bundle = new PlatformObservabilityBundle();
        $bundle->setContainer($container);
        $bundle->boot();

        return $bundle;
    }

    /**
     * Ends a span with one event more than the SDK keeps.
     */
    private static function dropSpanEvents(): void
    {
        $span = Telemetry::tracerProvider(new InMemoryExporter())->getTracer('monolog-wiring')->spanBuilder('dropping')->startSpan();
        for ($event = 0; $event <= 128; ++$event) {
            $span->addEvent('event ' . $event);
        }
        $span->end();
    }

    /**
     * An OTLP exporter of log records to a port where nothing listens, which it does not try again.
     */
    private static function unreachableExporter(): LogsExporter
    {
        $factory = new Psr17Factory();
        $client = new Client($factory, $factory, [\CURLOPT_CONNECTTIMEOUT_MS => 500, \CURLOPT_TIMEOUT_MS => 500]);
        $transport = new PsrTransportFactory($client, $factory, $factory)
            ->create('http://127.0.0.1:9/v1/logs', ContentTypes::JSON, timeout: 0.5, retryDelay: 0, maxRetries: 0);

        return new LogsExporter($transport);
    }

    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.bundles', ['MonologBundle' => MonologBundle::class, 'PlatformObservabilityBundle' => PlatformObservabilityBundle::class]);
        $container->setParameter('kernel.debug', false);
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        /** @var list<\Symfony\Component\DependencyInjection\Kernel\BundleInterface> $bundles */
        $bundles = [new MonologBundle(), new PlatformObservabilityBundle()];
        foreach ($bundles as $bundle) {
            $extension = $bundle->getContainerExtension();
            self::assertNotNull($extension);
            $container->registerExtension($extension);
            $container->loadFromExtension($extension->getAlias(), 'monolog' === $extension->getAlias() ? ['channels' => ['security', 'event']] : []);
            $bundle->build($container);
        }
        $container->register('security.untracked_token_storage', TokenStorage::class);
        $container->setAlias('test.token_storage', 'security.untracked_token_storage')->setPublic(true);
        $container->setAlias('test.logger', 'logger')->setPublic(true);
        $container->setAlias('test.logger.security', 'monolog.logger.security')->setPublic(true);
        $container->setAlias('test.logger.event', 'monolog.logger.event')->setPublic(true);
        $container->compile(true);

        return $container;
    }

    /**
     * @param array<string, mixed> $record
     *
     * @return list<mixed>
     */
    private static function fields(array $record, string ...$names): array
    {
        $fields = [];
        foreach ($names as $name) {
            self::assertArrayHasKey($name, $record);
            $fields[] = $record[$name];
        }

        return $fields;
    }
}
