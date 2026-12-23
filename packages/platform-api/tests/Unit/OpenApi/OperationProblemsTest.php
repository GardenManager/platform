<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Unit\OpenApi;

use GardenManager\Platform\Api\Idempotency\KeyedRoutes;
use GardenManager\Platform\Api\OpenApi\ApiOperation;
use GardenManager\Platform\Api\OpenApi\DeclaredProblem;
use GardenManager\Platform\Api\OpenApi\OperationProblems;
use GardenManager\Platform\Api\OpenApi\RequestProblems;
use GardenManager\Platform\Api\OpenApi\ValidatedClasses;
use GardenManager\Platform\Api\Tests\Fixture\OpenApi\FixedProblems;
use GardenManager\Platform\Api\Tests\Fixture\OpenApi\PlantInput;
use GardenManager\Platform\Api\Tests\Fixture\PlantNotFound;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Validator\Validation;

#[CoversClass(OperationProblems::class)]
#[CoversClass(RequestProblems::class)]
#[CoversClass(ValidatedClasses::class)]
final class OperationProblemsTest extends TestCase
{
    public function testCollectsTheProblemsOfTheSourcesAndOfTheOperationOncePerTypeAndInOrder(): void
    {
        $header = ['A' => ['description' => 'A header.', 'schema' => ['type' => 'string']]];
        $problems = new OperationProblems([
            new FixedProblems([DeclaredProblem::ofStatus(503), new DeclaredProblem(401, 'unauthenticated', 'Unauthenticated')]),
            new FixedProblems([new DeclaredProblem(401, 'unauthenticated', 'Unauthenticated', $header)]),
        ])->of(new ApiOperation('plant', 'GET', '/v1/plants/{id}', problems: [503, PlantNotFound::class, 404]));

        self::assertSame(['unauthenticated', 'not-found', 'plant-not-found', 'service-unavailable'], array_keys($problems));
        self::assertSame($header, ($problems['unauthenticated'] ?? null)?->headers);
    }

    /**
     * @param list<string> $types
     */
    #[DataProvider('requests')]
    public function testDerivesTheProblemsOfTheRequest(ApiOperation $operation, array $types): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $source = new RequestProblems(new KeyedRoutes(['exempt' => 'Changes nothing twice.']), new ValidatedClasses($validator));

        self::assertSame($types, array_keys(new OperationProblems([$source])->of($operation)));
    }

    /**
     * @return iterable<string, array{ApiOperation, list<string>}>
     */
    public static function requests(): iterable
    {
        $keys = ['idempotency-key-invalid', 'idempotency-key-missing'];

        yield 'a read' => [new ApiOperation('read', 'GET', '/v1/plants'), ['not-acceptable']];
        yield 'a path with an identifier' => [new ApiOperation('read', 'GET', '/v1/plants/{id}'), ['not-found', 'not-acceptable']];
        yield 'a list' => [new ApiOperation('list', 'GET', '/v1/plants', parameters: ['cursor']), ['cursor-invalid', 'not-acceptable']];
        yield 'a validated parameter' => [new ApiOperation('list', 'GET', '/v1/plants', parameters: ['bed'], validated: true), ['not-acceptable', 'validation-failed']];
        yield 'a POST' => [new ApiOperation('create', 'POST', '/v1/plants', input: PlantInput::class), ['bad-request', ...$keys, 'not-acceptable', 'idempotency-key-in-progress', 'unsupported-media-type', 'idempotency-key-reused', 'validation-failed']];
        yield 'a POST without a body' => [new ApiOperation('water', 'POST', '/v1/plants'), [...$keys, 'not-acceptable', 'idempotency-key-in-progress', 'idempotency-key-reused']];
        yield 'an exempt POST without a constraint' => [new ApiOperation('exempt', 'POST', '/v1/plants', input: stdClass::class), ['bad-request', 'not-acceptable', 'unsupported-media-type']];
        yield 'a PATCH' => [new ApiOperation('change', 'PATCH', '/v1/plants'), ['not-acceptable', 'version-stale', 'if-match-missing']];
        yield 'a DELETE' => [new ApiOperation('delete', 'DELETE', '/v1/plants'), ['not-acceptable']];
    }

    public function testNothingIsValidatedWithoutAValidator(): void
    {
        self::assertFalse(new ValidatedClasses()->has(PlantInput::class));
    }
}
