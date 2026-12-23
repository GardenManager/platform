<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Unit\Testing;

use GardenManager\Platform\Api\Idempotency\KeyedRoutes;
use GardenManager\Platform\Api\Testing\WriteRoutes;
use GardenManager\Platform\Api\Tests\Fixture\Concurrency\CarelessPlantController;
use GardenManager\Platform\Api\Tests\Fixture\Concurrency\ChangePlantController;
use GardenManager\Platform\Api\Tests\Fixture\Concurrency\VersionedPlant;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

#[CoversClass(WriteRoutes::class)]
final class WriteRoutesTest extends TestCase
{
    public function testAPostNeedsTheKeysOfTheServiceOrAnExemption(): void
    {
        $routes = $this->routes(['create' => ['POST', '/plants', CarelessPlantController::class, null]]);

        self::assertSame([], new WriteRoutes(new KeyedRoutes(), true)->violations($routes));
        self::assertSame([], new WriteRoutes(new KeyedRoutes(['create' => 'Changes nothing twice.']), false)->violations($routes));
        self::assertSame(['create'], array_keys(new WriteRoutes(new KeyedRoutes(), false)->violations($routes)));
    }

    public function testAnExemptionNamesAPost(): void
    {
        $routes = $this->routes(['read' => ['GET', '/plants', CarelessPlantController::class, null]]);
        $violations = new WriteRoutes(new KeyedRoutes(['read' => 'No POST.', 'gone' => 'No route.']), true)->violations($routes);

        self::assertSame(['gone', 'read'], array_keys($violations));
    }

    public function testAPatchComparesItsVersionAndItsPathIsReadWithATag(): void
    {
        $read = ['GET', '/plants/{id}', CarelessPlantController::class, VersionedPlant::class];
        $change = ['PATCH', '/plants/{id}', ChangePlantController::class . '::__invoke', null];
        $check = new WriteRoutes(new KeyedRoutes(), true);

        self::assertSame([], $check->violations($this->routes(['read' => $read, 'change' => $change])));
        self::assertStringContainsString('does not take', $check->violations($this->routes(['read' => $read, 'change' => ['PATCH', '/plants/{id}', CarelessPlantController::class, null]]))['change'] ?? '');
        self::assertStringContainsString('no GET of that path', $check->violations($this->routes(['change' => $change]))['change'] ?? '');
        self::assertStringContainsString('no GET of that path', $check->violations($this->routes(['read' => ['GET', '/plants/{id}', CarelessPlantController::class, stdClass::class], 'change' => $change]))['change'] ?? '');
        self::assertStringContainsString('no GET of that path', $check->violations($this->routes(['read' => ['GET', '/plants/{id}', 'api_platform.action.not_exposed', VersionedPlant::class], 'change' => $change]))['change'] ?? '');
    }

    /**
     * @param array<string, array{string, string, string, class-string|null}> $definitions the method, the path, the controller and the resource class
     */
    private function routes(array $definitions): RouteCollection
    {
        $routes = new RouteCollection();
        foreach ($definitions as $name => [$method, $path, $controller, $resource]) {
            $routes->add($name, new Route($path, ['_controller' => $controller, '_api_resource_class' => $resource], methods: [$method]));
        }

        return $routes;
    }
}
