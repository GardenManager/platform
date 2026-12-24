<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Unit\Audit;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\NotExposed;
use ApiPlatform\Metadata\Parameters;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\ReportsRead;
use GardenManager\Platform\Api\Audit\RouteAudit;
use GardenManager\Platform\Api\Audit\RouteAuditClassifier;
use GardenManager\Platform\Api\Audit\TenantPaths;
use GardenManager\Platform\Api\Tests\Fixture\Audit\ClassifiedController;
use GardenManager\Platform\Api\Tests\Fixture\OpenApi\PlantInput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

#[CoversClass(RouteAuditClassifier::class)]
final class RouteAuditClassifierTest extends TestCase
{
    public function testTheAttributeOfAControllerMethodComesBeforeThatOfItsClass(): void
    {
        $classifier = new RouteAuditClassifier(recordsReads: true);

        self::assertEquals(new RouteAudit(AuditClassification::StandardRead, 'garden.plant'), $classifier->classify('plants', self::route('/plants', 'list')));
        self::assertEquals(new RouteAudit(AuditClassification::SensitiveRead, 'garden.owner', id: 'owner'), $classifier->classify('owner', self::route('/owners/{owner}', 'owner')));
        self::assertEquals(new RouteAudit(AuditClassification::Write), $classifier->classify('water', self::route('/water', 'water', 'POST')));
    }

    public function testTheConfigurationGivesTheReasonOfARouteThatDeclaresNothing(): void
    {
        $classifier = new RouteAuditClassifier(['health' => 'Named.'], [PlantInput::class => 'A resource.']);

        self::assertEquals(new RouteAudit(AuditClassification::NotAudited, reason: 'Named.'), $classifier->classify('health', new Route('/health')));
        self::assertEquals(new RouteAudit(AuditClassification::NotAudited, reason: 'A resource.'), $classifier->classify('errors', new Route('/errors', ['_api_resource_class' => PlantInput::class])));
        self::assertEquals(new RouteAudit(AuditClassification::NotAudited, reason: 'All.'), new RouteAuditClassifier(notAudited: 'All.')->classify('any', new Route('/any')));
    }

    public function testARouteWithoutAClassificationIsAViolationByItsName(): void
    {
        $routes = new RouteCollection();
        $routes->add('watering', new Route('/watering'));
        $routes->add('water', self::route('/water', 'water', 'POST'));

        self::assertSame(['watering' => '/watering has no audit classification.'], new RouteAuditClassifier()->violations($routes));
    }

    /**
     * @return iterable<string, array{Route, string}>
     */
    public static function misfits(): iterable
    {
        yield 'a write that takes only GET' => [self::route('/water', 'water', 'GET'), 'takes a method that only reads, and is classified as a write.'];
        yield 'a write that takes GET too' => [new Route('/water', ['_controller' => ClassifiedController::class . '::water'], methods: ['GET', 'POST']), 'takes a method that only reads, and is classified as a write.'];
        yield 'a write that takes any method' => [new Route('/water', ['_controller' => ClassifiedController::class . '::water']), 'takes a method that only reads, and is classified as a write.'];
        yield 'a read that takes PATCH' => [self::route('/plants', 'list', 'PATCH'), 'takes a method other than GET and POST, and is classified as a read.'];
        yield 'a read that takes any method' => [new Route('/plants', ['_controller' => ClassifiedController::class . '::list']), 'takes a method other than GET and POST, and is classified as a read.'];
        yield 'a read without its path variable' => [self::route('/owners', 'owner'), 'has no path variable {owner}, which its audit classification names.'];
    }

    #[DataProvider('misfits')]
    public function testAClassificationThatDoesNotFitItsRouteIsAViolation(Route $route, string $problem): void
    {
        self::assertSame($problem, new RouteAuditClassifier(recordsReads: true)->classify('probe', $route));
    }

    public function testAStandardReadBelongsToATenant(): void
    {
        $tenants = new readonly class implements TenantPaths {
            public function covers(string $routePath): bool
            {
                return str_starts_with($routePath, '/gardens/{garden}');
            }
        };
        $classifier = new RouteAuditClassifier(recordsReads: true, tenants: $tenants);

        self::assertInstanceOf(RouteAudit::class, $classifier->classify('plants', self::route('/gardens/{garden}/plants', 'list')));
        self::assertSame('is classified as a standard read, but belongs to no tenant, whose audit log would hold it.', $classifier->classify('plants', self::route('/plants', 'list')));
        self::assertInstanceOf(RouteAudit::class, $classifier->classify('owner', self::route('/owners/{owner}', 'owner')), 'The handler of a sensitive read may find the tenant itself.');
    }

    public function testAReadOfAnApplicationThatRecordsNoneIsAViolation(): void
    {
        self::assertSame('is classified as a read, but the application records none: it needs PlatformAuditBundle.', new RouteAuditClassifier()->classify('plants', self::route('/plants', 'list')));
    }

    public function testADeclarationAndAReasonOfTheConfigurationExcludeEachOther(): void
    {
        self::assertSame('declares an audit classification, and the configuration gives a reason not to audit it.', new RouteAuditClassifier(['water' => 'Twice.'])->classify('water', self::route('/water', 'water', 'POST')));
    }

    public function testAnOperationOfApiPlatformNamesItsClassificationInItsExtraProperties(): void
    {
        $audit = new RouteAudit(AuditClassification::StandardRead, 'garden.plant', filters: ['bed']);
        $reported = new readonly class implements ReportsRead {
            public function readIds(): array
            {
                return [];
            }
        };
        $parameters = new Parameters(['bed' => new QueryParameter(key: 'bed')]);

        self::assertEquals($audit, self::classifyOperation(new Get(name: 'probe', class: $reported::class, parameters: $parameters, extraProperties: ['audit' => $audit])));
        self::assertEquals(new RouteAudit(AuditClassification::Write), self::classifyOperation(new Post(name: 'probe', class: $reported::class, extraProperties: ['audit' => AuditClassification::Write]), 'POST'));
        self::assertSame('has no audit classification.', self::classifyOperation(new Get(name: 'probe', class: $reported::class)));
        self::assertEquals(new RouteAudit(AuditClassification::NotAudited, reason: 'API Platform exposes no such item.'), self::classifyOperation(new NotExposed(name: 'probe', class: $reported::class)));
        self::assertSame('has no audit classification.', self::classifyOperation(new Get(name: 'probe', class: $reported::class, extraProperties: ['audit' => AuditClassification::StandardRead])));
        self::assertSame('has no query parameter "bed", which its audit classification names.', self::classifyOperation(new Get(name: 'probe', class: $reported::class, extraProperties: ['audit' => $audit])));
        self::assertSame(
            'is classified as a read, but its resource ' . PlantInput::class . ' does not implement ' . ReportsRead::class . '.',
            self::classifyOperation(new Get(name: 'probe', class: PlantInput::class, parameters: $parameters, extraProperties: ['audit' => $audit])),
        );
    }

    private static function classifyOperation(Get|NotExposed|Post $operation, string $method = 'GET'): RouteAudit|string
    {
        $resources = new readonly class ($operation) implements ResourceMetadataCollectionFactoryInterface {
            public function __construct(private Get|NotExposed|Post $operation) {}

            public function create(string $resourceClass): ResourceMetadataCollection
            {
                return new ResourceMetadataCollection($resourceClass, [new ApiResource(operations: ['probe' => $this->operation])]);
            }
        };

        return new RouteAuditClassifier(recordsReads: true, resources: $resources)
            ->classify('probe', new Route('/probe', ['_api_resource_class' => $operation->getClass(), '_api_operation_name' => 'probe'], methods: [$method]));
    }

    private static function route(string $path, string $action, string $method = 'GET'): Route
    {
        return new Route($path, ['_controller' => ClassifiedController::class . '::' . $action], methods: [$method]);
    }
}
