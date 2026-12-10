<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\DependencyInjection;

use GardenManager\Platform\Cqrs\Authorization\DevelopmentPrincipal;
use GardenManager\Platform\Cqrs\Authorization\InMemoryPermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\PermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\StubPermissionChecker;
use GardenManager\Platform\Cqrs\PlatformCqrsBundle;
use LogicException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Outside the development environments, requires an explicit PermissionChecker
 * and refuses any service of the checkers and the principal meant for development and tests.
 */
final class ReleaseGuardPass implements CompilerPassInterface
{
    private const array NOT_FOR_RELEASE = [StubPermissionChecker::class, InMemoryPermissionChecker::class, DevelopmentPrincipal::class];

    public function process(ContainerBuilder $container): void
    {
        $environment = $container->getParameter('kernel.environment');
        if (in_array($environment, PlatformCqrsBundle::DEVELOPMENT_ENVIRONMENTS, true)) {
            return;
        }
        if (!$container->has(PermissionChecker::class)) {
            throw new LogicException(sprintf(
                'The %s environment has no %s; alias it to a real permission checker.',
                (string) json_encode($environment),
                PermissionChecker::class,
            ));
        }
        $refused = array_map(strtolower(...), self::NOT_FOR_RELEASE);
        foreach ($container->getDefinitions() as $id => $definition) {
            $class = $container->getParameterBag()->resolveValue($definition->getClass() ?? $id);
            if (is_string($class) && in_array(strtolower(ltrim($class, '\\')), $refused, true)) {
                throw new LogicException(sprintf(
                    'The service %s is a %s, which runs in the %s environments only.',
                    $id,
                    $class,
                    implode(' and ', PlatformCqrsBundle::DEVELOPMENT_ENVIRONMENTS),
                ));
            }
        }
    }
}
