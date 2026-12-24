<?php

declare(strict_types=1);

namespace GardenManager\Platform\RateLimit\Tests\Unit\OpenApi;

use GardenManager\Platform\Api\OpenApi\ApiOperation;
use GardenManager\Platform\Api\OpenApi\DeclaredProblem;
use GardenManager\Platform\RateLimit\OpenApi\RateLimitProblems;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RateLimitProblems::class)]
final class RateLimitProblemsTest extends TestCase
{
    public function testALimitedOperationAnswersA429AndA503WhenItIsRefusedWithoutValkey(): void
    {
        $problems = new RateLimitProblems(['open' => 'allow', 'closed' => 'refuse']);

        self::assertEquals([DeclaredProblem::ofStatus(429)], [...$problems->problems(new ApiOperation('open', 'POST', '/v1/open'))]);
        self::assertEquals([DeclaredProblem::ofStatus(429), DeclaredProblem::ofStatus(503)], [...$problems->problems(new ApiOperation('closed', 'POST', '/v1/closed'))]);
        self::assertSame([], [...$problems->problems(new ApiOperation('other', 'POST', '/v1/other'))]);
    }
}
