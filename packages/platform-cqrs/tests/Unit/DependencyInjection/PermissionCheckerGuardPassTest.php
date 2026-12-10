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
     * @return iterable<string, array{class-string<PermissionChecker>}>
     */
    public static function checkersNotForProd(): iterable
    {
        yield 'stub' => [StubPermissionChecker::class];
        yield 'in memory' => [InMemoryPermissionChecker::class];
    }

    /**
     * @param class-string<PermissionChecker> $checker
     */
    #[DataProvider('checkersNotForProd')]
    public function testRefusesACheckerNotMeantForProd(string $checker): void
    {
        $this->expectException(LogicException::class);
        new PermissionCheckerGuardPass()->process($this->container('prod', $checker));
    }

    /**
     * @param class-string<PermissionChecker> $checker
     */
    #[DataProvider('checkersNotForProd')]
    public function testAcceptsItOutsideProd(string $checker): void
    {
        $container = $this->container('dev', $checker);

        new PermissionCheckerGuardPass()->process($container);

        self::assertSame($checker, $container->findDefinition(PermissionChecker::class)->getClass());
    }

    public function testAcceptsAnotherCheckerInProd(): void
    {
        $container = $this->container('prod', AllowingChecker::class);

        new PermissionCheckerGuardPass()->process($container);

        self::assertSame(AllowingChecker::class, $container->findDefinition(PermissionChecker::class)->getClass());
    }

    /**
     * @param class-string<PermissionChecker> $checker
     */
    private function container(string $environment, string $checker): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', $environment);
        $container->register($checker, $checker);
        $container->setAlias(PermissionChecker::class, $checker);

        return $container;
    }
}
