<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Fixture;

use GardenManager\Platform\Authz\Checker\OpenFgaPermissionChecker;
use GardenManager\Platform\Authz\Checker\RecentAuthorizationWrites;
use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\PlatformAuthzBundle;
use GardenManager\Platform\Authz\Testing\RecordingHttpClient;
use GardenManager\Platform\Tenancy\TenantContext;
use Redis;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * A kernel of FrameworkBundle and PlatformAuthzBundle, with the tenant context of platform-tenancy, the Valkey of the
 * integration tests and the client of the checker recorded.
 */
final class TestKernel extends Kernel implements CompilerPassInterface
{
    use MicroKernelTrait;

    private const array PUBLIC = [
        OpenFgaPermissionChecker::class, RecentAuthorizationWrites::class, OpenFgaClient::class, TenantContext::class,
        RecordingHttpClient::class, RecordingLogger::class,
    ];

    public function __construct()
    {
        parent::__construct('test', false);
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__, 2);
    }

    public function getCacheDir(): string
    {
        return $this->getProjectDir() . '/var/qa/kernel/test';
    }

    public function getLogDir(): string
    {
        return $this->getCacheDir() . '/log';
    }

    public function process(ContainerBuilder $container): void
    {
        foreach (self::PUBLIC as $id) {
            $container->findDefinition($id)->setPublic(true);
        }
    }

    private function getBundlesPath(): string
    {
        return __DIR__ . '/bundles.php';
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['secret' => 'platform-authz', 'test' => true]);
        $services = $container->services();
        $services->set(RecordingLogger::class);
        $services->alias('logger', RecordingLogger::class);
        $services->set(TenantContext::class)->tag('kernel.reset', ['method' => 'reset']);
        $services->set('Redis', Redis::class)->factory(TestValkey::connection(...));
        $services->set(RecordingHttpClient::class)
            ->decorate(PlatformAuthzBundle::HTTP_CLIENT)
            ->args([service('.inner')]);
    }
}
