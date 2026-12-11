<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Integration\Log;

use GardenManager\Platform\Observability\Log\CorrelationProcessor;
use GardenManager\Platform\Observability\Log\JsonLinesHandler;
use GardenManager\Platform\Observability\Log\OtlpHandler;
use GardenManager\Platform\Observability\Log\RedactingProcessor;
use GardenManager\Platform\Observability\PlatformObservabilityBundle;
use GardenManager\Platform\Observability\Testing\CapturedLog;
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

    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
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
