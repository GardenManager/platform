<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\DependencyInjection;

use GardenManager\Platform\Cqrs\Authorization\InMemoryPermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\PermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\StubPermissionChecker;
use GardenManager\Platform\Cqrs\DependencyInjection\PermissionCheckerGuardPass;
use GardenManager\Platform\Cqrs\Tests\Fixture\AllowingChecker;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

#[CoversClass(PermissionCheckerGuardPass::class)]
final class PermissionCheckerGuardPassTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedCheckers(): iterable
    {
        yield 'stub in prod' => ['prod', StubPermissionChecker::class];
        yield 'in memory in prod' => ['prod', InMemoryPermissionChecker::class];
        yield 'stub in staging' => ['staging', StubPermissionChecker::class];
        yield 'stub spelled in other letter case' => ['prod', strtoupper(StubPermissionChecker::class)];
    }

    #[DataProvider('refusedCheckers')]
    public function testRefusesACheckerMeantForDevelopmentOutsideIt(string $environment, string $class): void
    {
        $container = $this->container($environment, AllowingChecker::class);
        $container->register('wrapped_checker', $class);

        $this->expectException(LogicException::class);
        new PermissionCheckerGuardPass()->process($container);
    }

    public function testRequiresAnExplicitCheckerOutsideDevelopment(): void
    {
        $container = $this->container('prod', null);

        $this->expectExceptionMessageIsOrContains(PermissionChecker::class);
        new PermissionCheckerGuardPass()->process($container);
    }

    public function testAcceptsTheStubInDevelopment(): void
    {
        $container = $this->container('dev', StubPermissionChecker::class);

        new PermissionCheckerGuardPass()->process($container);

        self::assertSame(StubPermissionChecker::class, $container->findDefinition(PermissionChecker::class)->getClass());
    }

    public function testAcceptsAnotherCheckerInProd(): void
    {
        $container = $this->container('prod', AllowingChecker::class);

        new PermissionCheckerGuardPass()->process($container);

        self::assertSame(AllowingChecker::class, $container->findDefinition(PermissionChecker::class)->getClass());
    }

    /**
     * @param class-string<PermissionChecker>|null $checker
     */
    private function container(string $environment, ?string $checker): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', $environment);
        if (null !== $checker) {
            $container->register($checker, $checker);
            $container->setAlias(PermissionChecker::class, $checker);
        }

        return $container;
    }
}
