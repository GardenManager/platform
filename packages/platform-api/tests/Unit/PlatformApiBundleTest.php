<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Unit;

use GardenManager\Platform\Api\Health\HealthRouteLoader;
use GardenManager\Platform\Api\PlatformApiBundle;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;

#[CoversClass(PlatformApiBundle::class)]
final class PlatformApiBundleTest extends TestCase
{
    public function testDeclaresItsRoutesAndThoseOfApiPlatformTenantLessWhenTheTenancyBundleIsLoaded(): void
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new class extends Extension {
            public function load(array $configs, ContainerBuilder $container): void {}

            public function getAlias(): string
            {
                return 'platform_tenancy';
            }
        });

        $this->prepend($container);

        self::assertSame(
            [['tenant_less_routes' => PlatformApiBundle::TENANT_LESS_ROUTES, 'tenant_less_resources' => PlatformApiBundle::TENANT_LESS_RESOURCES]],
            $container->getExtensionConfig('platform_tenancy'),
        );
        foreach (array_keys(new HealthRouteLoader()->load('.', HealthRouteLoader::TYPE)->all()) as $route) {
            self::assertArrayHasKey($route, PlatformApiBundle::TENANT_LESS_ROUTES);
        }
    }

    public function testConfiguresNoTenancyWithoutTheTenancyBundle(): void
    {
        $container = new ContainerBuilder();

        $this->prepend($container);

        self::assertSame([], $container->getExtensionConfig('platform_tenancy'));
        self::assertSame([], $container->getExtensionConfig('platform_persistence'));
    }

    public function testTheHealthRoutesGetNoRequestTransactionWhenThePersistenceBundleIsLoaded(): void
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new class extends Extension {
            public function load(array $configs, ContainerBuilder $container): void {}

            public function getAlias(): string
            {
                return 'platform_persistence';
            }
        });

        $this->prepend($container);

        self::assertSame([['routes_without_transaction' => PlatformApiBundle::ROUTES_WITHOUT_TRANSACTION]], $container->getExtensionConfig('platform_persistence'));
        self::assertSame(
            array_keys(PlatformApiBundle::ROUTES_WITHOUT_TRANSACTION),
            array_keys(new HealthRouteLoader()->load('.', HealthRouteLoader::TYPE)->all()),
        );
    }

    private function prepend(ContainerBuilder $container): void
    {
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $extension = new PlatformApiBundle()->getContainerExtension();
        self::assertInstanceOf(PrependExtensionInterface::class, $extension);
        $container->registerExtension($extension);
        $extension->prepend($container);
    }
}
