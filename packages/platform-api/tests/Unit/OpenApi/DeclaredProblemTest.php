<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Unit\OpenApi;

use GardenManager\Platform\Api\OpenApi\DeclaredProblem;
use GardenManager\Platform\Api\Tests\Fixture\PlantLimitReached;
use GardenManager\Platform\Api\Tests\Fixture\PlantNotFound;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DeclaredProblem::class)]
final class DeclaredProblemTest extends TestCase
{
    public function testReadsTheClassOfAProblem(): void
    {
        $problem = DeclaredProblem::of(PlantNotFound::class);

        self::assertSame([404, 'plant-not-found', 'PlantNotFoundProblem', []], [$problem->status, $problem->type, $problem->name(), $problem->headers]);
        self::assertSame(['type', 'title', 'status'], $problem->schema()['required'] ?? null);
    }

    public function testReadsTheFurtherMembersOfAProblemAndTheHeaderOfALimit(): void
    {
        $problem = DeclaredProblem::of(PlantLimitReached::class);

        self::assertSame(['Retry-After'], array_keys($problem->headers));
        self::assertSame(['type', 'title', 'status', 'plantId'], $problem->schema()['required'] ?? null);
        self::assertSame(['type' => 'string'], ((array) ($problem->schema()['properties'] ?? []))['plantId'] ?? null);
        self::assertSame($problem->schema(), new DeclaredProblem($problem->status, $problem->type, $problem->title)->merge($problem)->schema());
    }

    public function testAStatusIsTheProblemOfAnHttpException(): void
    {
        $unavailable = DeclaredProblem::ofStatus(503);

        self::assertSame([503, 'service-unavailable', 'Service Unavailable', []], [$unavailable->status, $unavailable->type, $unavailable->title, $unavailable->headers]);
        self::assertSame(['Retry-After'], array_keys(DeclaredProblem::ofStatus(429)->headers));
    }

    public function testOnlyAFailedValidationHasViolations(): void
    {
        self::assertSame(['type', 'title', 'status', 'violations'], DeclaredProblem::validationFailed()->schema()['required'] ?? null);
        self::assertArrayNotHasKey('violations', (array) (DeclaredProblem::ofStatus(422)->schema()['properties'] ?? []));
    }

    public function testMergesTheHeadersOfOneProblemAndRefusesTwoProblemsOfOneType(): void
    {
        $header = ['description' => 'A header.', 'schema' => ['type' => 'string']];
        $problem = new DeclaredProblem(401, 'unauthenticated', 'Unauthenticated');

        self::assertSame(['A' => $header, 'B' => $header], $problem->merge(new DeclaredProblem(401, 'unauthenticated', 'Unauthenticated', ['A' => $header]))->merge(new DeclaredProblem(401, 'unauthenticated', 'Unauthenticated', ['B' => $header]))->headers);

        $this->expectException(LogicException::class);
        $problem->merge(new DeclaredProblem(403, 'unauthenticated', 'Unauthenticated'));
    }
}
