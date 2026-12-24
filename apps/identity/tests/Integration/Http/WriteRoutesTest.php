<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Http;

use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use GardenManager\Platform\Api\Idempotency\IdempotencyKeys;
use GardenManager\Platform\Api\Idempotency\KeyedRoutes;
use GardenManager\Platform\Api\Testing\WriteRoutes;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * Every POST needs an idempotency key or is exempt with a reason, and every PATCH compares the version of its If-Match.
 */
#[CoversNothing]
final class WriteRoutesTest extends KernelTestCase
{
    public function testEveryPostAndPatchUsesTheSharedMechanism(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $router = $container->get(RouterInterface::class);
        $keyed = $container->get(KeyedRoutes::class);
        $resources = $container->get('api_platform.metadata.resource.metadata_collection_factory');
        self::assertInstanceOf(RouterInterface::class, $router);
        self::assertInstanceOf(KeyedRoutes::class, $keyed);
        self::assertInstanceOf(ResourceMetadataCollectionFactoryInterface::class, $resources);

        self::assertSame([], new WriteRoutes($keyed, $container->has(IdempotencyKeys::class), $resources)->violations($router->getRouteCollection()));
    }

    public function testOnlyTheseEndpointsAreExemptFromTheKey(): void
    {
        $keyed = self::getContainer()->get(KeyedRoutes::class);
        self::assertInstanceOf(KeyedRoutes::class, $keyed);

        self::assertSame(
            ['start_session', 'enter_tenant', 'sign_up', 'redeem_bootstrap_token', 'preview_invitation', 'accept_invitation'],
            array_values(array_filter($keyed->exempt(), static fn(string $route): bool => !str_starts_with($route, 'test_'))),
        );
    }
}
