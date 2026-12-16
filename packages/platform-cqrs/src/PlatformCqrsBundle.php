<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs;

use GardenManager\Platform\Cqrs\Authorization\AuthenticatedPrincipal;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Authorization\DenyingPermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\DevelopmentPrincipal;
use GardenManager\Platform\Cqrs\Authorization\InMemoryPermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\InterimPermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\NoAuthentication;
use GardenManager\Platform\Cqrs\Authorization\PermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\StubPermissionChecker;
use GardenManager\Platform\Cqrs\DependencyInjection\BusMiddlewarePass;
use GardenManager\Platform\Cqrs\DependencyInjection\HandlerBusPass;
use GardenManager\Platform\Cqrs\DependencyInjection\ReleaseGuardPass;
use GardenManager\Platform\Cqrs\Message\Command;
use GardenManager\Platform\Cqrs\Message\Query;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Cqrs\Messenger\MessageKindMiddleware;
use GardenManager\Platform\Cqrs\Messenger\PermissionDeclarations;
use GardenManager\Platform\Cqrs\Messenger\PermissionMiddleware;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Configures command.bus (kind, permission, validation, transaction) and query.bus (kind, permission).
 * An application answers permission checks by aliasing PermissionChecker to its own checker; only the
 * development environments get the stub as a default, and only test gets InMemoryPermissionChecker.
 * Likewise CurrentPrincipal defaults to DevelopmentPrincipal in the development environments only.
 * DenyingPermissionChecker and NoAuthentication are there to be aliased by an application that has
 * no real checker or authenticator yet; with SecurityBundle, AuthenticatedPrincipal by one that authenticates.
 * InterimPermissionChecker denies like DenyingPermissionChecker unless INTERIM_ALLOW_ALL_PERMISSIONS is true.
 */
final class PlatformCqrsBundle extends AbstractBundle
{
    public const string MESSAGE_KIND_MIDDLEWARE = 'platform_cqrs.middleware.message_kind';
    public const array DEVELOPMENT_ENVIRONMENTS = ['dev', 'test'];

    /**
     * @return array<string, array{middleware: list<string|array{id: string, arguments: list<string>}>, unwrap_exceptions: true}>
     */
    public static function buses(): array
    {
        return [
            'command.bus' => ['middleware' => [
                ['id' => self::MESSAGE_KIND_MIDDLEWARE, 'arguments' => [Command::class]],
                PermissionMiddleware::class,
                'validation',
                'doctrine_transaction',
            ], 'unwrap_exceptions' => true],
            'query.bus' => ['middleware' => [
                ['id' => self::MESSAGE_KIND_MIDDLEWARE, 'arguments' => [Query::class]],
                PermissionMiddleware::class,
            ], 'unwrap_exceptions' => true],
        ];
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->prependExtensionConfig('framework', [
            'validation' => ['enabled' => true],
            'messenger' => ['default_bus' => 'command.bus', 'buses' => self::buses()],
        ]);
    }

    /**
     * @param array<array-key, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();
        $services->set(self::MESSAGE_KIND_MIDDLEWARE, MessageKindMiddleware::class)->abstract();
        $services->set(PermissionDeclarations::class);
        $services->set(PermissionMiddleware::class)
            ->args([service(PermissionChecker::class), service(PermissionDeclarations::class)]);
        $services->set(DenyingPermissionChecker::class);
        $container->parameters()->set('env(' . InterimPermissionChecker::SETTING . ')', 'false');
        $services->set(InterimPermissionChecker::class)
            ->args(['%env(bool:' . InterimPermissionChecker::SETTING . ')%', service('logger')]);
        $services->set(NoAuthentication::class);
        $bundles = $builder->getParameter('kernel.bundles');
        if (is_array($bundles) && in_array(SecurityBundle::class, $bundles, true)) {
            $services->set(AuthenticatedPrincipal::class)->args([service('security.token_storage')]);
        }
        $environment = $builder->getParameter('kernel.environment');
        if (in_array($environment, self::DEVELOPMENT_ENVIRONMENTS, true)) {
            $services->set(StubPermissionChecker::class)->args([service('logger')]);
            $services->alias(PermissionChecker::class, StubPermissionChecker::class);
            $services->set(DevelopmentPrincipal::class);
            $services->alias(CurrentPrincipal::class, DevelopmentPrincipal::class);
        }
        if ('test' === $environment) {
            $services->set(InMemoryPermissionChecker::class);
        }
        $services->set(CommandBus::class)->args([service('command.bus')]);
        $services->set(QueryBus::class)->args([service('query.bus')]);
    }

    public function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new BusMiddlewarePass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 10);
        $container->addCompilerPass(new HandlerBusPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -10);
        $container->addCompilerPass(new ReleaseGuardPass(), PassConfig::TYPE_BEFORE_REMOVING);
    }
}
