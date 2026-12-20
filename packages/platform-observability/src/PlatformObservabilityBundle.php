<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability;

use GardenManager\Platform\Observability\Log\CorrelationProcessor;
use GardenManager\Platform\Observability\Log\HealthCheckRequests;
use GardenManager\Platform\Observability\Log\JsonLinesHandler;
use GardenManager\Platform\Observability\Log\NoTenant;
use GardenManager\Platform\Observability\Log\OtlpHandler;
use GardenManager\Platform\Observability\Log\PrincipalIdSource;
use GardenManager\Platform\Observability\Log\RedactingProcessor;
use GardenManager\Platform\Observability\Log\Redaction;
use GardenManager\Platform\Observability\Log\SdkLog;
use GardenManager\Platform\Observability\Log\SecurityTokenPrincipalId;
use GardenManager\Platform\Observability\Log\TenantIdSource;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Observability\Trace\CurrentSpanTraceContext;
use GardenManager\Platform\Observability\Trace\TraceContext;
use Monolog\Processor\PsrLogMessageProcessor;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\MonologBundle\MonologBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * The trace context of the current span as the TraceContext service, and the logs of every channel but event as JSON
 * lines on the standard output and as OTLP log records, each with its trace, span, tenant and principal and without
 * credentials. The OpenTelemetry SDK's own lines are the channel opentelemetry, as JSON lines only, which the booted
 * kernel lends to SdkLog. Tracing itself is set up by OpenTelemetry\Telemetry when the package is autoloaded, before
 * the kernel exists. LOG_LEVEL sets the lowest level written, info by default and debug in the test environment, where
 * the lines go to CapturedLog instead of the standard output.
 */
final class PlatformObservabilityBundle extends AbstractBundle
{
    public const string LOG_LEVEL_PARAMETER = 'platform_observability.log_level';
    public const string SDK_LOGGER = 'platform_observability.sdk_logger';

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if (!$builder->hasExtension('monolog')) {
            return;
        }
        $builder->prependExtensionConfig('monolog', [
            'channels' => [SdkLog::CHANNEL],
            'handlers' => [
                'platform_json_lines' => ['type' => 'service', 'id' => JsonLinesHandler::class, 'channels' => ['!event']],
                'platform_otlp' => ['type' => 'service', 'id' => OtlpHandler::class, 'channels' => ['!event', '!' . SdkLog::CHANNEL]],
            ],
        ]);
    }

    public function boot(): void
    {
        $logger = $this->sdkLogger();
        if (null !== $logger) {
            SdkLog::attach($logger);
        }
    }

    public function shutdown(): void
    {
        $logger = $this->sdkLogger();
        if (null !== $logger) {
            SdkLog::detach($logger);
        }
    }

    /**
     * @param array<array-key, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $test = 'test' === $builder->getParameter('kernel.environment');
        $container->parameters()->set(self::LOG_LEVEL_PARAMETER, $test ? 'debug' : 'info');
        $level = '%env(default:' . self::LOG_LEVEL_PARAMETER . ':LOG_LEVEL)%';

        $services = $container->services();
        $services->set(CurrentSpanTraceContext::class);
        $services->alias(TraceContext::class, CurrentSpanTraceContext::class);

        $services->set(SecurityTokenPrincipalId::class)->args([service('security.untracked_token_storage')->nullOnInvalid()]);
        $services->alias(PrincipalIdSource::class, SecurityTokenPrincipalId::class);
        $services->set(NoTenant::class);
        $services->alias(TenantIdSource::class, NoTenant::class);
        $services->set(HealthCheckRequests::class)->args([service('request_stack')->nullOnInvalid()]);
        $services->set(Redaction::class);

        // Processors with a higher priority run first: the placeholders of a message take redacted values.
        $services->set(CorrelationProcessor::class)
            ->args([service(TraceContext::class), service(PrincipalIdSource::class), service(TenantIdSource::class)])
            ->tag('monolog.processor', ['priority' => 128]);
        $services->set(RedactingProcessor::class)
            ->args([service(Redaction::class)])
            ->tag('monolog.processor', ['priority' => 64]);
        $services->set('platform_observability.log.message_placeholders', PsrLogMessageProcessor::class)
            ->tag('monolog.processor', ['priority' => 32]);

        $services->set(JsonLinesHandler::class)
            ->args([
                $level,
                service(HealthCheckRequests::class),
                $test ? inline_service()->factory(CapturedLog::stream(...)) : null,
            ]);
        $services->set(OtlpHandler::class)->args([$level, service(HealthCheckRequests::class)]);

        $bundles = $builder->hasParameter('kernel.bundles') ? $builder->getParameter('kernel.bundles') : [];
        if (is_array($bundles) && in_array(MonologBundle::class, $bundles, true)) {
            $services->alias(self::SDK_LOGGER, 'monolog.logger.' . SdkLog::CHANNEL)->public();
        }
    }

    private function sdkLogger(): ?LoggerInterface
    {
        $logger = $this->container?->get(self::SDK_LOGGER, ContainerInterface::NULL_ON_INVALID_REFERENCE);

        return $logger instanceof LoggerInterface ? $logger : null;
    }
}
