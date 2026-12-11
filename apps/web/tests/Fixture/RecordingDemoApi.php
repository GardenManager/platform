<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Fixture;

use GardenManager\Web\DesignSystem\Infrastructure\Demo\DemoApi;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The demo list API in the kernel tests, as the mock response factory of design_system.demo.client: DemoApi, unless
 * answer() replaced the answers of a path. It records every request it receives.
 */
final class RecordingDemoApi
{
    /** @var array<string, list<MockResponse>> the next answers by method and path */
    private static array $answers = [];

    /** @var list<array{method: string, path: string, query: array<string, string>, body: string}> */
    private static array $requests = [];

    /**
     * Forgets the earlier requests and answers.
     */
    public static function start(): void
    {
        self::$answers = [];
        self::$requests = [];
    }

    /**
     * Answers the next requests of $method to $path, such as /v1/plants, with $responses, one each, in order.
     */
    public static function answer(string $method, string $path, MockResponse ...$responses): void
    {
        self::$answers[$method . ' ' . $path] = array_values($responses);
    }

    /**
     * @param array<string, mixed> $body
     */
    public static function json(array $body, int $status = 200): MockResponse
    {
        return new MockResponse(json_encode($body, JSON_THROW_ON_ERROR), ['http_code' => $status, 'response_headers' => ['Content-Type' => 'application/json']]);
    }

    /**
     * @param array<string, mixed> $members
     */
    public static function problem(int $status, array $members): MockResponse
    {
        return new MockResponse(json_encode($members, JSON_THROW_ON_ERROR), ['http_code' => $status, 'response_headers' => ['Content-Type' => 'application/problem+json']]);
    }

    /**
     * @return list<array{method: string, path: string, query: array<string, string>, body: string}>
     */
    public static function requests(): array
    {
        return self::$requests;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function __invoke(string $method, string $url, array $options = []): MockResponse
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $parsed);
        $query = [];
        foreach ($parsed as $name => $value) {
            $query[(string) $name] = is_string($value) ? $value : '?';
        }
        $body = $options['body'] ?? '';
        self::$requests[] = ['method' => $method, 'path' => $path, 'query' => $query, 'body' => is_string($body) ? $body : '?'];

        $scripted = self::$answers[$method . ' ' . $path] ?? [];
        if ([] !== $scripted) {
            $answer = array_shift($scripted);
            self::$answers[$method . ' ' . $path] = $scripted;

            return $answer;
        }

        return new DemoApi()($method, $url, $options);
    }
}
