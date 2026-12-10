<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\DependencyInjection;

use GardenManager\Platform\Cqrs\Authorization\InMemoryPermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\PermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\StubPermissionChecker;
use LogicException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Refuses to build the prod container while a checker meant for development or tests answers permission checks.
 */
final class PermissionCheckerGuardPass implements CompilerPassInterface
{
    private const array NOT_FOR_PROD = [StubPermissionChecker::class, InMemoryPermissionChecker::class];

    public function process(ContainerBuilder $container): void
    {
        if ('prod' !== $container->getParameter('kernel.environment')) {
            return;
        }
        $class = $container->getParameterBag()->resolveValue($container->findDefinition(PermissionChecker::class)->getClass());
        if (in_array($class, self::NOT_FOR_PROD, true)) {
            throw new LogicException(sprintf(
                'The %s service is %s, which must not run in the prod environment. Alias it to a real permission checker.',
                PermissionChecker::class,
                $class,
            ));
        }
    }
}
