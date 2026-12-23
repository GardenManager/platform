<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\Tests\Unit\Http;

use GardenManager\Platform\Api\OpenApi\ApiOperation;
use GardenManager\Platform\Api\OpenApi\DeclaredProblem;
use GardenManager\Platform\Security\Http\AuthenticationProblems;
use GardenManager\Platform\Security\Http\BearerChallenge;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[CoversClass(AuthenticationProblems::class)]
final class AuthenticationProblemsTest extends TestCase
{
    public function testDeclaresTheAnswerOfTheChallenge(): void
    {
        $problems = [...new AuthenticationProblems()->problems(new ApiOperation('me', 'GET', '/v1/me'))];
        $answer = new BearerChallenge()->start(new Request());
        $body = json_decode((string) $answer->getContent(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(1, $problems);
        $problem = $problems[0] ?? null;
        self::assertInstanceOf(DeclaredProblem::class, $problem);
        self::assertIsArray($body);
        self::assertSame([$answer->getStatusCode(), $body['type'] ?? null, $body['title'] ?? null], [$problem->status, $problem->type, $problem->title]);
        self::assertSame(['WWW-Authenticate'], array_keys($problem->headers));
        self::assertTrue($answer->headers->has('WWW-Authenticate'));
    }
}
