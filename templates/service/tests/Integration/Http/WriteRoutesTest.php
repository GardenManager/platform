<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Integration\Http;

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
}
