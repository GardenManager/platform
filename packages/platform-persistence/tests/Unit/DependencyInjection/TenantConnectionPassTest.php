<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Unit\DependencyInjection;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\DBAL\DriverManager;
use GardenManager\Platform\Persistence\Dbal\TenantConnection;
use GardenManager\Platform\Persistence\DependencyInjection\TenantConnectionPass;
use GardenManager\Platform\Persistence\Exception\TenantResultCache;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

#[CoversClass(TenantConnectionPass::class)]
final class TenantConnectionPassTest extends TestCase
{
    private ContainerBuilder $container;

    protected function setUp(): void
    {
        $this->container = new ContainerBuilder();
        $this->container->setParameter('platform_persistence.tenant_connection', 'tenant');
        foreach (['default', 'tenant'] as $name) {
            $id = sprintf('doctrine.dbal.%s_connection', $name);
            $this->container->register($id, Connection::class)->setArguments([['driver' => 'pdo_pgsql']]);
            $this->container->register($id . '.configuration', Configuration::class);
        }
    }

    public function testOnlyTheSelectedConnectionGetsTheWrapper(): void
    {
        $this->container->getDefinition('doctrine.dbal.default_connection.configuration')
            ->addMethodCall('setResultCache', [new Reference('cache')]);
        new TenantConnectionPass()->process($this->container);

        self::assertSame(['driver' => 'pdo_pgsql'], $this->container->getDefinition('doctrine.dbal.default_connection')->getArgument(0));
        self::assertSame(['driver' => 'pdo_pgsql', 'wrapperClass' => TenantConnection::class], $this->container->getDefinition('doctrine.dbal.tenant_connection')->getArgument(0));
    }

    public function testAnExplicitResultCacheOnTheTenantConnectionFailsTheBuild(): void
    {
        $this->container->getDefinition('doctrine.dbal.tenant_connection.configuration')
            ->addMethodCall('setResultCache', [new Reference('cache')]);

        $this->expectException(TenantResultCache::class);
        new TenantConnectionPass()->process($this->container);
    }

    public function testAConflictingWrapperFailsTheBuild(): void
    {
        $this->container->getDefinition('doctrine.dbal.tenant_connection')
            ->setArgument(0, ['wrapperClass' => PrimaryReadReplicaConnection::class]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains(TenantConnection::class);
        new TenantConnectionPass()->process($this->container);
    }

    public function testTheConnectionReturnedByTheFactoryMustStillHaveTheWrapper(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('database URL');
        TenantConnectionPass::checkWrapper(DriverManager::getConnection(['driver' => 'pdo_pgsql']));
    }
}
