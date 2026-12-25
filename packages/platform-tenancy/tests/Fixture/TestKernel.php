<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Fixture;

use GardenManager\Platform\Tenancy\Membership\TenantMembership;
use GardenManager\Platform\Tenancy\Status\MemberTenantStatuses;
use GardenManager\Platform\Tenancy\Status\TenantStatus;
use GardenManager\Platform\Tenancy\Status\TenantStatuses;
use GardenManager\Platform\Tenancy\TenantContext;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * A kernel with the probe routes: one tenant-scoped, three tenant-less and one unclassified. Every tenant is active
 * but those a test sets in FixedTenantStatuses, unless another source of the statuses is given, and admits its
 * principal but those a test refuses in FixedTenantMembership, as a member that FixedMemberTenantStatuses knows or not.
 */
final class TestKernel extends Kernel implements CompilerPassInterface
{
    use MicroKernelTrait;

    /**
     * @param class-string<TenantStatuses> $statuses
     */
    public function __construct(
        string $environment = 'test',
        private readonly string $statuses = FixedTenantStatuses::class,
    ) {
        parent::__construct($environment, false);
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__, 2);
    }

    public function getCacheDir(): string
    {
        return sprintf('%s/var/qa/kernel/%s-%s', $this->getProjectDir(), $this->environment, hash('xxh128', $this->statuses));
    }

    public function getLogDir(): string
    {
        return $this->getCacheDir() . '/log';
    }

    public function process(ContainerBuilder $container): void
    {
        $container->getDefinition(TenantContext::class)->setPublic(true);
        $container->getDefinition(FixedTenantStatuses::class)->setPublic(true);
        $container->getDefinition(FixedTenantMembership::class)->setPublic(true);
        $container->getDefinition(FixedMemberTenantStatuses::class)->setPublic(true);
        $container->getDefinition('logger')->setPublic(true);
    }

    private function getBundlesPath(): string
    {
        return __DIR__ . '/bundles.php';
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['secret' => 'platform-tenancy', 'test' => true]);
        $container->extension('platform_tenancy', ['tenant_less_routes' => ['listed' => 'The probe of a listed route.']]);

        $container->services()->set('logger', RecordingLogger::class);
        $container->services()->set(FixedTenantStatuses::class)->args([TenantStatus::Active]);
        $container->services()->alias(TenantStatuses::class, $this->statuses);
        $container->services()->set(FixedTenantMembership::class);
        $container->services()->alias(TenantMembership::class, FixedTenantMembership::class);
        $container->services()->set(FixedMemberTenantStatuses::class);
        $container->services()->alias(MemberTenantStatuses::class, FixedMemberTenantStatuses::class);
        $services = $container->services()->defaults()->autowire()->public()->tag('controller.service_arguments');
        $services->set(ProbeController::class);
        $services->set(TenantLessController::class);
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('tenant', '/v1/tenants/{tenantId}/probe')->controller(ProbeController::class . '::tenant');
        $routes->add('tenant_less_method', '/v1/probe')->controller([ProbeController::class, 'tenantLess']);
        $routes->add('tenant_less_class', '/v1/tenant-less')->controller(TenantLessController::class);
        $routes->add('listed', '/v1/listed')->controller(ProbeController::class . '::tenant');
        $routes->add('unclassified', '/v1/unclassified')->controller(ProbeController::class . '::tenant');
    }
}
