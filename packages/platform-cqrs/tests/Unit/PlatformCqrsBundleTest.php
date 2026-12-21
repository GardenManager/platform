<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit;

use GardenManager\Platform\Cqrs\Authorization\AuthenticatedPrincipal;
use GardenManager\Platform\Cqrs\Authorization\PermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\PermissionVoter;
use GardenManager\Platform\Cqrs\Message\Command;
use GardenManager\Platform\Cqrs\Message\Query;
use GardenManager\Platform\Cqrs\Messenger\PermissionMiddleware;
use GardenManager\Platform\Cqrs\PlatformCqrsBundle;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

#[CoversClass(PlatformCqrsBundle::class)]
final class PlatformCqrsBundleTest extends TestCase
{
    public function testOrdersTheMiddlewareOfBothBuses(): void
    {
        $kind = static fn(string $message): array => ['id' => PlatformCqrsBundle::MESSAGE_KIND_MIDDLEWARE, 'arguments' => [$message]];

        self::assertSame([
            'command.bus' => [
                'middleware' => [$kind(Command::class), PermissionMiddleware::class, 'validation', 'doctrine_transaction'],
                'unwrap_exceptions' => true,
            ],
            'query.bus' => ['middleware' => [$kind(Query::class), PermissionMiddleware::class], 'unwrap_exceptions' => true],
        ], PlatformCqrsBundle::buses());
    }

    public function testOffersTheAuthenticatedPrincipalWithSecurityBundle(): void
    {
        $container = $this->load([FrameworkBundle::class, SecurityBundle::class]);

        self::assertEquals([new Reference('security.token_storage')], $container->getDefinition(AuthenticatedPrincipal::class)->getArguments());
    }

    public function testRegistersThePermissionVoterOnTheCheckerWithSecurityBundle(): void
    {
        $voter = $this->load([FrameworkBundle::class, SecurityBundle::class])->getDefinition(PermissionVoter::class);

        self::assertEquals([new Reference(PermissionChecker::class)], $voter->getArguments());
        self::assertTrue($voter->hasTag('security.voter'));
    }

    public function testDoesNotOfferTheAuthenticatedPrincipalOrThePermissionVoterWithoutSecurityBundle(): void
    {
        $container = $this->load([FrameworkBundle::class]);

        self::assertFalse($container->hasDefinition(AuthenticatedPrincipal::class));
        self::assertFalse($container->hasDefinition(PermissionVoter::class));
    }

    /**
     * @param list<class-string> $bundles
     */
    private function load(array $bundles): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'prod');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $container->setParameter('kernel.bundles', array_combine(array_map(static fn(string $class): string => substr((string) strrchr($class, '\\'), 1), $bundles), $bundles));
        $extension = new PlatformCqrsBundle()->getContainerExtension();
        self::assertNotNull($extension);
        $extension->load([], $container);

        return $container;
    }
}
