<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Fixture\OpenApi;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use GardenManager\Platform\Api\OpenApi\ApiOperations;
use GardenManager\Platform\Api\Tests\Fixture\Concurrency\VersionedPlant;
use LogicException;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;

/**
 * The operations of a resource by name with their routes, each under /v1 and its URI template.
 */
final readonly class PlantOperations implements ResourceMetadataCollectionFactoryInterface, RouterInterface
{
    /**
     * @param array<string, HttpOperation> $operations
     */
    private function __construct(private array $operations) {}

    /**
     * @param array<string, HttpOperation> $operations
     */
    public static function of(array $operations): ApiOperations
    {
        $resource = new self($operations);

        return new ApiOperations($resource, $resource);
    }

    public function create(string $resourceClass): ResourceMetadataCollection
    {
        return new ResourceMetadataCollection($resourceClass, [new ApiResource(operations: $this->operations)]);
    }

    public function getRouteCollection(): RouteCollection
    {
        $routes = new RouteCollection();
        $routes->add('health', new Route('/health/live'));
        foreach ($this->operations as $name => $operation) {
            $routes->add($name, new Route('/v1' . $operation->getUriTemplate() . '.{_format}', ['_api_resource_class' => VersionedPlant::class, '_api_operation_name' => $name], methods: [$operation->getMethod()]));
        }

        return $routes;
    }

    public function setContext(RequestContext $context): void {}

    public function getContext(): RequestContext
    {
        return new RequestContext();
    }

    /**
     * @param array<array-key, mixed> $parameters
     */
    public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
    {
        throw new LogicException('These routes generate no URL.');
    }

    /**
     * @return array<string, mixed>
     */
    public function match(string $pathinfo): array
    {
        throw new LogicException('These routes match no path.');
    }
}
