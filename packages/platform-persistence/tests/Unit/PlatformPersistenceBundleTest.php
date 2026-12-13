<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Unit;

use GardenManager\Platform\Persistence\Console\CommandsOutsideTransaction;
use GardenManager\Platform\Persistence\Dbal\TenantTransactionMiddleware;
use GardenManager\Platform\Persistence\Dbal\TransactionGuard;
use GardenManager\Platform\Persistence\Http\RequestTransaction;
use GardenManager\Platform\Persistence\PlatformPersistenceBundle;
use GardenManager\Platform\Persistence\PrincipalIdSetting;
use GardenManager\Platform\Persistence\System\SystemConnection;
use GardenManager\Platform\Persistence\TenantIdSetting;
use GardenManager\Platform\Persistence\TenantTransaction;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

#[CoversClass(PlatformPersistenceBundle::class)]
final class PlatformPersistenceBundleTest extends TestCase
{
    public function testTheMiddlewareGuardsOnlyTheTenantConnection(): void
    {
        self::assertSame([['connection' => 'default']], $this->load()->getDefinition(TenantTransactionMiddleware::class)->getTag('doctrine.middleware'));
        self::assertSame([['connection' => 'tenant']], $this->load(['tenant_connection' => 'tenant'])->getDefinition(TenantTransactionMiddleware::class)->getTag('doctrine.middleware'));
    }

    public function testTheTenantTransactionIsThatOfTheTenantConnectionAndResetsWithTheWorker(): void
    {
        $transaction = $this->load(['tenant_connection' => 'tenant'])->getDefinition(TenantTransaction::class);

        self::assertEquals([new Reference('doctrine.dbal.tenant_connection'), new Reference('logger')], $transaction->getArguments());
        self::assertSame([['method' => 'reset']], $transaction->getTag('kernel.reset'));
    }

    public function testTheRequestTransactionBeginsAfterTheTenantResolverAt7(): void
    {
        $listeners = $this->load()->getDefinition(RequestTransaction::class)->getTag('kernel.event_listener');

        self::assertSame([
            ['event' => 'kernel.request', 'method' => 'begin', 'priority' => 6],
            ['event' => 'kernel.response', 'method' => 'commit', 'priority' => -2048],
            ['event' => 'kernel.exception', 'method' => 'rollBack', 'priority' => 2048],
            ['event' => 'kernel.terminate', 'method' => 'end'],
        ], $listeners);
    }

    public function testNoServiceGetsTheGuardByAutowiring(): void
    {
        $container = $this->load();

        self::assertSame(TransactionGuard::class, $container->getDefinition(PlatformPersistenceBundle::TRANSACTION_GUARD)->getClass());
        self::assertFalse($container->has(TransactionGuard::class));
    }

    public function testTheTenantIsATransactionSetting(): void
    {
        $container = $this->load();

        self::assertTrue($container->getDefinition(TenantIdSetting::class)->hasTag(PlatformPersistenceBundle::TRANSACTION_SETTING_TAG));
    }

    public function testThePrincipalIsATransactionSetting(): void
    {
        $container = $this->load();

        self::assertTrue($container->getDefinition(PrincipalIdSetting::class)->hasTag(PlatformPersistenceBundle::TRANSACTION_SETTING_TAG));
    }

    public function testTheSchemaToolsAndTheListedCommandsRunOutsideATransaction(): void
    {
        $commands = $this->load(['commands_outside_transaction' => ['app:job' => 'A job of its own.']])->getDefinition(CommandsOutsideTransaction::class);

        self::assertSame(PlatformPersistenceBundle::SCHEMA_COMMANDS + ['app:job' => 'A job of its own.'], $commands->getArgument(1));
    }

    public function testThereIsNoSystemConnectionWithoutAUrl(): void
    {
        self::assertFalse($this->load()->hasDefinition(SystemConnection::class));
    }

    public function testAUrlMakesTheSystemConnection(): void
    {
        $system = $this->load(['system_connection' => ['url' => '%env(DATABASE_SYSTEM_URL)%']])->getDefinition(SystemConnection::class);

        self::assertSame(['%env(DATABASE_SYSTEM_URL)%'], $system->getArguments());
        self::assertFalse($system->isPublic());
    }

    #[TestWith(['routes_without_transaction', 'platform_api_liveness', 'A route without a transaction needs a reason'])]
    #[TestWith(['commands_outside_transaction', 'app:job', 'A command outside a transaction needs a reason'])]
    public function testRefusesAnEntryWithoutAReason(string $list, string $name, string $message): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains($message);

        $this->load([$list => [$name => " \t"]]);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function load(array $config = []): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $extension = new PlatformPersistenceBundle()->getContainerExtension();
        self::assertNotNull($extension);
        $extension->load([$config], $container);

        return $container;
    }
}
