<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Unit\Http;

use GardenManager\Platform\Api\Http\Problem;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Problem::class)]
final class ProblemTest extends TestCase
{
    /**
     * @return iterable<string, array{int, string, string}>
     */
    public static function statuses(): iterable
    {
        yield '404' => [404, 'not-found', 'Not Found'];
        yield '405' => [405, 'method-not-allowed', 'Method Not Allowed'];
        yield '500' => [500, 'internal-server-error', 'Internal Server Error'];
        yield 'apostrophe' => [418, 'i-m-a-teapot', 'I\'m a teapot'];
        yield 'unknown' => [499, 'http-499', 'Unknown Status'];
    }

    #[DataProvider('statuses')]
    public function testTheTypeOfAStatusIsTheSlugOfItsText(int $status, string $type, string $title): void
    {
        $problem = Problem::forStatus($status);

        self::assertSame([$status, $type, $title], [$problem->status, $problem->type, $problem->title]);
    }

    public function testTheResponseIsProblemJson(): void
    {
        $response = new Problem(409, 'plant-moved', 'Plant moved', 'Plant 7 moved.', ['plant' => 7], ['Retry-After' => '5'])->toResponse();

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertSame('5', $response->headers->get('Retry-After'));
        self::assertSame(
            ['type' => 'plant-moved', 'title' => 'Plant moved', 'status' => 409, 'detail' => 'Plant 7 moved.', 'plant' => 7],
            json_decode((string) $response->getContent(), true),
        );
    }

    public function testAProblemWithoutDetailHasNoDetailMember(): void
    {
        $body = json_decode((string) Problem::forStatus(404)->toResponse()->getContent(), true);

        self::assertSame(['type' => 'not-found', 'title' => 'Not Found', 'status' => 404], $body);
    }
}
