<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Unit\OpenApi;

use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Response;
use GardenManager\Platform\Api\OpenApi\ApiOperation;
use GardenManager\Platform\Api\OpenApi\ApiOperations;
use GardenManager\Platform\Api\Tests\Fixture\Concurrency\VersionedPlant;
use GardenManager\Platform\Api\Tests\Fixture\OpenApi\PlantInput;
use GardenManager\Platform\Api\Tests\Fixture\OpenApi\PlantOperations;
use GardenManager\Platform\Api\Tests\Fixture\PlantNotFound;
use GardenManager\Platform\Api\Tests\Fixture\StaticCheck;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Validator\Constraints\NotBlank;

#[CoversClass(ApiOperations::class)]
#[CoversClass(ApiOperation::class)]
final class ApiOperationsTest extends TestCase
{
    public function testReadsTheOperationOfARoute(): void
    {
        $operations = PlantOperations::of([
            'plants' => new Get(uriTemplate: '/plants', provider: StaticCheck::class, parameters: ['cursor' => new QueryParameter(), 'bed' => new QueryParameter(constraints: [new NotBlank()])]),
            'plant' => new Get(uriTemplate: '/plants/{id}', extraProperties: ['problems' => [PlantNotFound::class, 429]]),
        ]);

        self::assertSame(['plants', 'plant'], array_keys($operations->all()));
        self::assertEquals(new ApiOperation('plants', 'GET', '/v1/plants', [StaticCheck::class], null, ['cursor', 'bed'], true), $operations->of('plants'));
        self::assertEquals(new ApiOperation('plant', 'GET', '/v1/plants/{id}', problems: [PlantNotFound::class, 429]), $operations->of('plant'));
        self::assertNull($operations->of('health'));
        self::assertNull($operations->of('unknown'));
    }

    /**
     * @param class-string|null $input
     */
    #[DataProvider('bodies')]
    public function testKnowsTheClassOfTheBody(HttpOperation $operation, ?string $input): void
    {
        self::assertSame($input, PlantOperations::of(['operation' => $operation])->of('operation')?->input);
    }

    /**
     * @return iterable<string, array{HttpOperation, class-string|null}>
     */
    public static function bodies(): iterable
    {
        yield 'an input class' => [new Post(uriTemplate: '/plants', input: ['class' => PlantInput::class]), PlantInput::class];
        yield 'the resource' => [new Post(uriTemplate: '/plants'), VersionedPlant::class];
        yield 'input: false' => [new Post(uriTemplate: '/plants', input: false), null];
        yield 'input: false as the metadata hold it' => [new Post(uriTemplate: '/plants', input: ['class' => null]), null];
        yield 'deserialize: false' => [new Put(uriTemplate: '/plants/{id}', deserialize: false), null];
        yield 'a method without a body' => [new Delete(uriTemplate: '/plants/{id}'), null];
    }

    #[DataProvider('undeclarable')]
    public function testRefusesWhatIsNoProblem(mixed $problems): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('a problem is a class of');

        PlantOperations::of(['plant' => new Get(uriTemplate: '/plants/{id}', extraProperties: ['problems' => $problems])])->all();
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function undeclarable(): iterable
    {
        yield 'another class' => [[stdClass::class]];
        yield 'a type' => [['plant-not-found']];
        yield 'no list' => ['plant-not-found'];
    }

    public function testRefusesAProblemDocumentedByHand(): void
    {
        $documented = static fn(int $status): ApiOperations => PlantOperations::of(['plant' => new Get(uriTemplate: '/plants/{id}', openapi: new Operation(responses: [$status => new Response('By hand.')]))]);
        self::assertCount(1, $documented(204)->all());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('documents the response 404 itself');
        $documented(404)->all();
    }
}
