<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Unit\Testing;

use GardenManager\Platform\Api\OpenApi\DeclaredProblem;
use GardenManager\Platform\Api\Testing\OpenApiProblems;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(OpenApiProblems::class)]
final class OpenApiProblemsTest extends TestCase
{
    private const array TENANT = ['tenant-access-revoked' => 403, 'tenant-suspended' => 403, 'tenant-not-found' => 404, 'tenant-provisioning' => 409, 'tenant-deleting' => 410];

    public function testReadsTheProblemsOfEachOperation(): void
    {
        $problems = new OpenApiProblems($this->document('get', '/v1/plants', ['unauthenticated' => 401, 'plant-not-found' => 404, 'not-found' => 404]));

        self::assertSame(['GET /v1/plants' => ['unauthenticated' => 401, 'plant-not-found' => 404, 'not-found' => 404]], $problems->all());
        self::assertSame([], $problems->violations());
    }

    public function testNamesTheSharedProblemsThatAnOperationLacks(): void
    {
        $missing = fn(array $document): string => implode('', new OpenApiProblems($document)->violations());

        self::assertStringContainsString('unauthenticated', $missing($this->document('get', '/v1/plants', ['not-found' => 404])));
        self::assertStringContainsString('the default response', $missing($this->document('get', '/v1/plants', ['unauthenticated' => 401], default: false)));

        $path = '/v1/tenants/{tenantId}/plants';
        self::assertSame('', $missing($this->document('get', $path, ['unauthenticated' => 401] + self::TENANT)));
        foreach (array_keys(self::TENANT) as $type) {
            self::assertStringContainsString($type, $missing($this->document('get', $path, array_diff_key(['unauthenticated' => 401] + self::TENANT, [$type => 0]))));
        }

        $keys = ['idempotency-key-missing' => 400, 'idempotency-key-invalid' => 400, 'idempotency-key-in-progress' => 409, 'idempotency-key-reused' => 422];
        self::assertSame('', $missing($this->document('post', '/v1/plants', ['unauthenticated' => 401] + $keys, 'Idempotency-Key', ['Idempotency-Replayed' => []])));
        self::assertStringContainsString('the header Idempotency-Replayed', $missing($this->document('post', '/v1/plants', ['unauthenticated' => 401] + $keys, 'Idempotency-Key')));
        foreach (array_keys($keys) as $type) {
            self::assertStringContainsString($type, $missing($this->document('post', '/v1/plants', array_diff_key(['unauthenticated' => 401] + $keys, [$type => 0]), 'Idempotency-Key')));
        }

        $versions = ['version-stale' => 412, 'if-match-missing' => 428];
        self::assertSame('', $missing($this->document('patch', '/v1/plants', ['unauthenticated' => 401] + $versions, 'If-Match')));
        foreach (array_keys($versions) as $type) {
            self::assertStringContainsString($type, $missing($this->document('patch', '/v1/plants', array_diff_key(['unauthenticated' => 401] + $versions, [$type => 0]), 'If-Match')));
        }
    }

    public function testRefusesAnErrorThatIsNoProblem(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('GET /v1/plants 404 is no application/problem+json.');

        new OpenApiProblems(['paths' => ['/v1/plants' => ['get' => ['responses' => ['404' => ['description' => 'Not found']]]]]])->all();
    }

    /**
     * @param array<string, int>                $problems the status by type
     * @param array<string, array<mixed, mixed>> $headers of the success response
     *
     * @return array<string, mixed>
     */
    private function document(string $method, string $path, array $problems, ?string $header = null, array $headers = [], bool $default = true): array
    {
        $schemas = [];
        $byStatus = [];
        foreach ($problems as $type => $status) {
            $problem = new DeclaredProblem($status, $type, $type);
            $schemas[$problem->name()] = $problem->schema();
            $byStatus[$status][] = ['$ref' => '#/components/schemas/' . $problem->name()];
        }
        $responses = ['200' => ['description' => 'A success.', 'headers' => $headers]];
        $shared = [];
        foreach ($byStatus as $status => $references) {
            $shared['Status' . $status] = ['content' => ['application/problem+json' => ['schema' => 1 === count($references) ? $references[0] : ['oneOf' => $references]]]];
            $responses[(string) $status] = ['$ref' => '#/components/responses/Status' . $status];
        }

        return [
            'paths' => [$path => [$method => [
                'parameters' => null === $header ? [] : [['name' => $header, 'in' => 'header']],
                'responses' => $responses + ($default ? ['default' => ['description' => 'Any other.']] : []),
            ]]],
            'components' => ['schemas' => $schemas, 'responses' => $shared],
        ];
    }
}
