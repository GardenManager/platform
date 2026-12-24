<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs;

use GardenManager\Platform\Api\Idempotency\KeyOwner;
use GardenManager\Platform\Api\OpenApi\ProblemSource;
use GardenManager\Platform\Api\OpenApi\ValidatedClasses;
use GardenManager\Platform\Cqrs\Authorization\AuthenticatedPrincipal;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Authorization\NoPermissions;
use GardenManager\Platform\Cqrs\Authorization\PermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\PermissionVoter;
use GardenManager\Platform\Cqrs\Authorization\PrincipalKeyOwner;
use GardenManager\Platform\Cqrs\DependencyInjection\BusMiddlewarePass;
use GardenManager\Platform\Cqrs\DependencyInjection\HandlerBusPass;
use GardenManager\Platform\Cqrs\Message\Command;
use GardenManager\Platform\Cqrs\Message\Query;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Cqrs\Messenger\MessageKindMiddleware;
use GardenManager\Platform\Cqrs\Messenger\PermissionDeclarations;
use GardenManager\Platform\Cqrs\Messenger\PermissionMiddleware;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Cqrs\OpenApi\MessageProblems;
use GardenManager\Platform\Cqrs\OpenApi\OperationMessages;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Configures command.bus (kind, permission, validation, transaction) and query.bus (kind, permission).
 * An application aliases PermissionChecker to its checker in every environment, or its container does not build, and
 * CurrentPrincipal to AuthenticatedPrincipal, which is there with SecurityBundle, once it serves requests of a
 * principal. With SecurityBundle, PermissionVoter answers is_granted() of a permission on an ObjectReference through
 * the same checker.
 */
final class PlatformCqrsBundle extends AbstractBundle
{
    public const string MESSAGE_KIND_MIDDLEWARE = 'platform_cqrs.middleware.message_kind';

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
        $services->set(NoPermissions::class);
        $services->set(OperationMessages::class);
        $services->set(MessageProblems::class)
            ->args([service(OperationMessages::class), service(ValidatedClasses::class)])
            ->tag(ProblemSource::TAG);
        $services->set(PrincipalKeyOwner::class)->args([service(CurrentPrincipal::class)]);
        $services->alias(KeyOwner::class, PrincipalKeyOwner::class);
        $bundles = $builder->getParameter('kernel.bundles');
        if (is_array($bundles) && in_array(SecurityBundle::class, $bundles, true)) {
            $services->set(AuthenticatedPrincipal::class)->args([service('security.token_storage')]);
            $services->set(PermissionVoter::class)->args([service(PermissionChecker::class)])->tag('security.voter');
        }
        $services->set(CommandBus::class)->args([service('command.bus')]);
        $services->set(QueryBus::class)->args([service('query.bus')]);
    }

    public function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new BusMiddlewarePass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 10);
        $container->addCompilerPass(new HandlerBusPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -10);
    }
}
