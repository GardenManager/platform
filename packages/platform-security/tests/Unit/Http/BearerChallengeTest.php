<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\Tests\Unit\Http;

use GardenManager\Platform\Security\Http\BearerChallenge;
use GardenManager\Platform\Security\Tests\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;

#[CoversClass(BearerChallenge::class)]
final class BearerChallengeTest extends TestCase
{
    public function testARequestWithoutATokenGetsAProblemAndTheBareChallenge(): void
    {
        $response = new BearerChallenge()->start(Request::create('/v1/me'));

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertSame('Bearer', $response->headers->get('WWW-Authenticate'));
        self::assertSame([
            'type' => 'unauthenticated',
            'title' => 'Unauthenticated',
            'status' => 401,
            'detail' => 'The request carries no bearer access token.',
        ], self::json($response));
    }

    public function testARefusedTokenGetsAProblemAndTheInvalidTokenChallengeAndItsReasonIsLogged(): void
    {
        $logger = new RecordingLogger();
        $exception = new BadCredentialsException('Invalid credentials.', previous: new RuntimeException('The token expired.'));

        $response = new BearerChallenge($logger)->onAuthenticationFailure(Request::create('/v1/me'), $exception);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertSame('Bearer error="invalid_token"', $response->headers->get('WWW-Authenticate'));
        self::assertSame([
            'type' => 'unauthenticated',
            'title' => 'Unauthenticated',
            'status' => 401,
            'detail' => 'The access token is not valid.',
        ], self::json($response));
        self::assertSame([['info', 'An access token was refused: {reason}', ['reason' => 'The token expired.']]], $logger->records);
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function json(Response $response): array
    {
        $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }
}
