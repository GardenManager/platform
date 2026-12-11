<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Fixture;

use LogicException;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The API of identity in the kernel tests, as the mock response factory of its scoped client. Like identity it answers
 * the login hook and GET /v1/me with the user that start() sets, and a request without a bearer token with a 401
 * problem; answer() replaces the answer of one endpoint. It records every request it receives.
 */
final class StubIdentityApi
{
    public const string BASE_URI = 'https://api.test/identity/';
    public const string ME = self::BASE_URI . 'v1/me';
    public const string SESSION = self::BASE_URI . 'v1/me/session';

    private static string $principalId = '';
    private static ?string $displayName = null;
    private static ?string $email = null;

    /** @var array<string, MockResponse> by method and URL */
    private static array $answers = [];

    /** @var list<array{method: string, url: string, headers: array<string, list<string>>, body: string}> */
    private static array $requests = [];

    /**
     * Forgets the earlier requests and answers, and answers for this user record.
     */
    public static function start(string $principalId, ?string $displayName, ?string $email = null): void
    {
        self::$principalId = $principalId;
        self::$displayName = $displayName;
        self::$email = $email;
        self::$answers = [];
        self::$requests = [];
    }

    /**
     * Answers every later request of $method to $url with $response.
     */
    public static function answer(string $method, string $url, MockResponse $response): void
    {
        self::$answers[$method . ' ' . $url] = $response;
    }

    /**
     * @return array<string, mixed>
     */
    public static function user(): array
    {
        return ['principalId' => self::$principalId, 'displayName' => self::$displayName, 'email' => self::$email];
    }

    /**
     * @param array<string, mixed>  $members
     * @param array<string, string> $headers
     */
    public static function problem(int $status, array $members, array $headers = []): MockResponse
    {
        return new MockResponse(json_encode($members, JSON_THROW_ON_ERROR), [
            'http_code' => $status,
            'response_headers' => ['Content-Type' => 'application/problem+json', ...$headers],
        ]);
    }

    /**
     * @return list<array{method: string, url: string, headers: array<string, list<string>>, body: string}>
     */
    public static function requests(): array
    {
        return self::$requests;
    }

    /**
     * @return array{method: string, url: string, headers: array<string, list<string>>, body: string}
     */
    public static function lastRequest(): array
    {
        $request = end(self::$requests);

        return false === $request ? throw new LogicException('identity received no request.') : $request;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function __invoke(string $method, string $url, array $options = []): MockResponse
    {
        $headers = [];
        $normalized = $options['normalized_headers'] ?? [];
        foreach (is_array($normalized) ? $normalized : [] as $name => $lines) {
            foreach (is_array($lines) ? $lines : [] as $line) {
                $headers[(string) $name][] = is_string($line) ? (string) preg_replace('/^[^:]+:\s*/', '', $line) : '';
            }
        }
        $body = $options['body'] ?? '';
        self::$requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => is_string($body) ? $body : '?'];

        $answer = self::$answers[$method . ' ' . $url] ?? null;
        if (null !== $answer) {
            return $answer;
        }
        if (!isset($headers['authorization'])) {
            return self::problem(401, ['type' => 'unauthenticated', 'title' => 'Unauthenticated', 'status' => 401], ['WWW-Authenticate' => 'Bearer']);
        }

        return match ($method . ' ' . $url) {
            'POST ' . self::SESSION, 'GET ' . self::ME => new MockResponse(
                json_encode(self::user(), JSON_THROW_ON_ERROR),
                ['response_headers' => ['Content-Type' => 'application/json']],
            ),
            default => self::problem(404, ['type' => 'not-found', 'title' => 'Not Found', 'status' => 404]),
        };
    }
}
