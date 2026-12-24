<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Authentication\Infrastructure\TokenStore;

use GardenManager\Platform\ApiClient\AccessTokenSource;
use GardenManager\Platform\ApiClient\Http\BearerTokenHttpClient;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\RetryWithRefreshedToken;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(RetryWithRefreshedToken::class)]
final class RetryWithRefreshedTokenTest extends TestCase
{
    /**
     * @return iterable<string, array{string|null, string|null, int, int, list<string>}>
     */
    public static function answers(): iterable
    {
        yield 'a token that another request refreshed' => ['old', 'new', 401, 200, ['Bearer old', 'Bearer new']];
        yield 'a refused token without another' => ['old', 'old', 401, 401, ['Bearer old']];
        yield 'a session that ended' => ['old', null, 401, 401, ['Bearer old']];
        yield 'a session without a token' => [null, null, 401, 401, ['']];
        yield 'another refusal' => ['old', 'new', 403, 403, ['Bearer old']];
        yield 'a success' => ['old', 'new', 200, 200, ['Bearer old']];
    }

    /**
     * @param list<string> $expected the authorization of each request
     */
    #[DataProvider('answers')]
    public function testSendsTheRequestAgainOnlyWithAnotherToken(?string $used, ?string $refreshed, int $first, int $status, array $expected): void
    {
        $source = new class ($used) implements AccessTokenSource {
            public function __construct(
                public ?string $token,
            ) {}

            public function accessToken(): ?string
            {
                return $this->token;
            }
        };
        $sent = [];
        $api = new MockHttpClient(static function (string $method, string $url, array $options) use ($source, $refreshed, $first, &$sent): MockResponse {
            $headers = $options['normalized_headers'] ?? [];
            $lines = is_array($headers) ? $headers['authorization'] ?? [] : [];
            $line = is_array($lines) ? $lines[0] ?? '' : '';
            $sent[] = [$method, $url, $options['body'] ?? null, str_replace('Authorization: ', '', is_string($line) ? $line : '')];
            $source->token = $refreshed;

            return new MockResponse('{}', ['http_code' => 1 === count($sent) ? $first : 200]);
        }, 'https://api.test/');

        $response = new RetryWithRefreshedToken(new BearerTokenHttpClient($api, $source), $source)->request('POST', 'v1/things', ['body' => 'the body']);

        self::assertSame($status, $response->getStatusCode());
        self::assertSame(array_map(static fn(string $authorization): array => ['POST', 'https://api.test/v1/things', 'the body', $authorization], $expected), $sent);
    }
}
