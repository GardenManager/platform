<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Tests\Fixture;

use GardenManager\Platform\Cqrs\Authorization\NoPermissions;
use GardenManager\Platform\Cqrs\Authorization\PermissionChecker;
use GardenManager\Platform\Temporal\Starter\DbalStartRepository;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * A service with only the starter, on the database and the Temporal server of the environment. With $killBeforeConfirm
 * the starter kills its own process when it is about to remove a start that Temporal confirmed.
 */
final class StarterKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(private readonly bool $killBeforeConfirm = false)
    {
        // Not test, whose logs stay in memory.
        parent::__construct('dev', false);
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__, 2);
    }

    public function getCacheDir(): string
    {
        return sprintf('%s/gm-starter-kernel/%s', sys_get_temp_dir(), $this->killBeforeConfirm ? 'kill-before-confirm' : 'starter');
    }

    public function getLogDir(): string
    {
        return $this->getCacheDir() . '/log';
    }

    private function getBundlesPath(): string
    {
        return __DIR__ . '/bundles.php';
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['secret' => 'platform-temporal']);
        $container->extension('platform_tenancy', ['membership_gate' => ['enabled' => false, 'reason' => 'The kernel serves no request.']]);
        $container->extension('doctrine', ['dbal' => ['url' => '%env(DATABASE_URL)%']]);
        $container->extension('platform_persistence', ['system_connection' => ['url' => '%env(DATABASE_SYSTEM_URL)%']]);
        $container->extension('platform_temporal', ['task_queue' => 'identity', 'starter' => [
            'address' => '%env(TEMPORAL_ADDRESS)%',
            'namespace' => '%env(TEMPORAL_NAMESPACE)%',
        ]]);
        $container->services()->alias(PermissionChecker::class, NoPermissions::class);
        if ($this->killBeforeConfirm) {
            $container->services()->set(KillBeforeConfirm::class)
                ->decorate(DbalStartRepository::class)
                ->args([service('.inner'), service('logger')]);
        }
    }

    private function configureRoutes(RoutingConfigurator $routes): void {}
}
