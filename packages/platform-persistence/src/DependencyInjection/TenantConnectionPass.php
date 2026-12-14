<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\DependencyInjection;

use Doctrine\DBAL\Connection;
use GardenManager\Platform\Persistence\Dbal\TenantConnection;
use GardenManager\Platform\Persistence\Exception\TenantResultCache;
use LogicException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class TenantConnectionPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $name = $container->getParameter('platform_persistence.tenant_connection');
        if (!is_string($name)) {
            throw new LogicException('Expected a tenant connection name.');
        }

        $id = sprintf('doctrine.dbal.%s_connection', $name);
        $connection = $container->getDefinition($id);
        $options = $connection->getArgument(0);
        if (!is_array($options) || TenantConnection::class !== ($options['wrapperClass'] ?? TenantConnection::class)) {
            throw new LogicException(sprintf('The tenant connection "%s" requires %s as its DBAL wrapper.', $name, TenantConnection::class));
        }
        if ($container->getDefinition($id . '.configuration')->hasMethodCall('setResultCache')) {
            throw new TenantResultCache(sprintf('Remove result_cache from the tenant connection "%s".', $name));
        }

        $options['wrapperClass'] = TenantConnection::class;
        $connection->setClass(TenantConnection::class)->setArgument(0, $options);
        $connection->setConfigurator([self::class, 'checkWrapper']);
    }

    // DoctrineBundle merges URL options over the compiled connection parameters.
    public static function checkWrapper(Connection $connection): void
    {
        if (!$connection instanceof TenantConnection) {
            throw new LogicException('The database URL must not override the tenant connection wrapper.');
        }
    }
}
