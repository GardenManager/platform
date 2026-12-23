<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Unit\Testing;

use GardenManager\Platform\Api\OpenApi\DeclaredProblem;
use GardenManager\Platform\Api\Testing\OpenApiProblems;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(OpenApiProblems::class)]
final class OpenApiProblemsTest extends TestCase
{
    private const array TENANT = ['tenant-access-revoked' => 403, 'tenant-suspended' => 403, 'tenant-not-found' => 404, 'tenant-provisioning' => 409, 'tenant-deleting' => 410];

    private const array EVERY = ['unauthenticated' => 401, 'not-acceptable' => 406];

    public function testReadsTheProblemsOfEachOperation(): void
    {
        $declared = ['plant-not-found' => 404, 'not-found' => 404] + self::EVERY;
        $problems = new OpenApiProblems($this->document('get', '/v1/plants', $declared));

        self::assertEquals(['GET /v1/plants' => $declared], $problems->all());
        self::assertSame([], $problems->violations());
        self::assertSame([], $problems->without('not-found'));
        self::assertSame(['GET /v1/plants'], $problems->without('permission-denied'));
    }

    /**
     * @param array<string, int>   $problems each of which the operation has to declare besides those of every operation
     * @param array<string, mixed> $operation
     */
    #[DataProvider('operations')]
    public function testNamesEachSharedProblemThatAnOperationLacks(string $method, string $path, array $problems, array $operation = []): void
    {
        $problems += self::EVERY;
        self::assertSame([], new OpenApiProblems($this->document($method, $path, $problems, $operation))->violations());

        foreach (array_keys($problems) as $type) {
            $violations = new OpenApiProblems($this->document($method, $path, array_diff_key($problems, [$type => 0]), $operation))->violations();
            self::assertSame(['does not declare ' . $type . '.'], array_values($violations));
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: array<string, int>, 3?: array<string, mixed>}>
     */
    public static function operations(): iterable
    {
        $keys = ['idempotency-key-missing' => 400, 'idempotency-key-invalid' => 400, 'idempotency-key-in-progress' => 409, 'idempotency-key-reused' => 422];

        yield 'any' => ['get', '/v1/plants', []];
        yield 'an identifier in the path' => ['get', '/v1/plants/{id}', ['not-found' => 404]];
        yield 'a tenant' => ['get', '/v1/tenants/{tenantId}', ['not-found' => 404, 'service-unavailable' => 503] + self::TENANT];
        yield 'below a tenant' => ['get', '/v1/tenants/{tenantId}/plants', ['not-found' => 404, 'service-unavailable' => 503] + self::TENANT];
        yield 'a list' => ['get', '/v1/plants', ['cursor-invalid' => 400], ['parameters' => [['name' => 'cursor', 'in' => 'query']]]];
        yield 'a body' => ['put', '/v1/plants', ['bad-request' => 400, 'unsupported-media-type' => 415], ['requestBody' => ['required' => true]]];
        yield 'a key' => ['post', '/v1/plants', $keys, ['parameters' => [['name' => 'Idempotency-Key', 'in' => 'header']]]];
        yield 'a version' => ['patch', '/v1/plants', ['version-stale' => 412, 'if-match-missing' => 428], ['parameters' => [['name' => 'If-Match', 'in' => 'header']]]];
    }

    public function testNamesTheMissingDefaultResponseHeaderAndCheck(): void
    {
        $violation = fn(array $problems, array $operation = [], bool $complete = false): string => implode('', new OpenApiProblems($this->document('post', '/v1/plants', $problems + self::EVERY, $operation, $complete))->violations());

        self::assertSame('does not declare the default response.', $violation([]));
        self::assertStringContainsString('the header Idempotency-Replayed', $violation([], ['parameters' => [['name' => 'Idempotency-Key', 'in' => 'header']]]));
        self::assertSame('does not declare service-unavailable.', $violation(['permission-denied' => 403], complete: true));
    }

    public function testRefusesAnErrorThatIsNoProblem(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('GET /v1/plants 404 is no application/problem+json.');

        new OpenApiProblems(['paths' => ['/v1/plants' => ['get' => ['responses' => ['404' => ['description' => 'Not found']]]]]])->all();
    }

    /**
     * @param array<string, int>   $problems  the status by type
     * @param array<string, mixed> $operation
     * @param bool                 $complete  with the default response and the mark of a replay
     *
     * @return array<string, mixed>
     */
    private function document(string $method, string $path, array $problems, array $operation = [], bool $complete = true): array
    {
        $schemas = [];
        $byStatus = [];
        foreach ($problems as $type => $status) {
            $problem = new DeclaredProblem($status, $type, $type);
            $schemas[$problem->name()] = $problem->schema();
            $byStatus[$status][] = ['$ref' => '#/components/schemas/' . $problem->name()];
        }
        $responses = ['200' => ['description' => 'A success.', 'headers' => $complete ? ['Idempotency-Replayed' => []] : []]];
        $shared = [];
        foreach ($byStatus as $status => $references) {
            $shared['Status' . $status] = ['content' => ['application/problem+json' => ['schema' => 1 === count($references) ? $references[0] : ['oneOf' => $references]]]];
            $responses[(string) $status] = ['$ref' => '#/components/responses/Status' . $status];
        }

        return [
            'paths' => [$path => [$method => $operation + [
                'responses' => $responses + ($complete ? ['default' => ['description' => 'Any other.']] : []),
            ]]],
            'components' => ['schemas' => $schemas, 'responses' => $shared],
        ];
    }
}
