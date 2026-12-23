<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Tests\Unit;

use GardenManager\Platform\ApiClient\ApiClient;
use GardenManager\Platform\ApiClient\Exception\ApiClientError;
use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Platform\ApiClient\Exception\ApiForbidden;
use GardenManager\Platform\ApiClient\Exception\ApiNotFound;
use GardenManager\Platform\ApiClient\Exception\ApiPreconditionFailed;
use GardenManager\Platform\ApiClient\Exception\ApiProblemException;
use GardenManager\Platform\ApiClient\Exception\ApiServerError;
use GardenManager\Platform\ApiClient\Exception\ApiTransportFailed;
use GardenManager\Platform\ApiClient\Exception\ApiUnauthenticated;
use GardenManager\Platform\ApiClient\Exception\ApiValidationFailed;
use GardenManager\Platform\ApiClient\Pagination\CursorPage;
use GardenManager\Platform\ApiClient\Problem\Problem;
use GardenManager\Platform\ApiClient\Problem\Violation;
use GardenManager\Platform\ApiClient\VersionedItem;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Throwable;

#[CoversClass(ApiClient::class)]
#[CoversClass(ApiException::class)]
#[CoversClass(ApiProblemException::class)]
#[CoversClass(ApiTransportFailed::class)]
#[CoversClass(Problem::class)]
#[CoversClass(Violation::class)]
#[CoversClass(CursorPage::class)]
#[CoversClass(VersionedItem::class)]
final class ApiClientTest extends TestCase
{
    private const string BASE_URI = 'https://api.test/identity/';
    private const string URL = 'https://api.test/identity/v1/me';

    /** @var array<string, mixed> */
    private array $sent = [];

    public function testReturnsTheJsonObjectOfASuccessfulAnswerToARequestUnderTheBaseUri(): void
    {
        $user = ['principalId' => 'fe217bf0-b015-58f6-9a73-8385a26fd1e8', 'displayName' => 'Alice Example', 'email' => null];

        $answer = $this->client(self::json($user))->request('GET', 'v1/me');

        self::assertSame($user, $answer);
        self::assertSame('GET', $this->sent['method'] ?? null);
        self::assertSame(self::URL, $this->sent['url'] ?? null);
        self::assertSame(['Accept: application/json, application/problem+json'], $this->sent['accept'] ?? null);
    }

    public function testAnAnswerWithoutABodyIsAnEmptyObject(): void
    {
        self::assertSame([], $this->client(new MockResponse('', ['http_code' => 204]))->request('POST', 'v1/me/session'));
    }

    public function testAnItemComesWithItsEtagAndACreationAndAChangeSendTheirHeaders(): void
    {
        $item = $this->client(new MockResponse('{"name":"Basil"}', ['response_headers' => ['Content-Type' => 'application/json', 'ETag' => '"3"']]))->item('v1/me');
        self::assertEquals(new VersionedItem(['name' => 'Basil'], '"3"'), $item);

        self::assertSame(['id' => '7'], $this->client(self::json(['id' => '7']))->create('v1/plants', 'key-1', ['name' => 'Basil']));
        self::assertSame(['POST', ['Idempotency-Key: key-1'], null, ['Content-Type: application/json'], '{"name":"Basil"}'], $this->write());
        $this->client(self::json(['name' => 'Thyme']))->change('v1/plants/7', '"3"', ['name' => 'Thyme']);
        self::assertSame(['PATCH', null, ['If-Match: "3"'], ['Content-Type: application/merge-patch+json'], '{"name":"Thyme"}'], $this->write());
        $this->client(self::json([]))->change('v1/plants/7', '"3"', []);
        self::assertSame('{}', $this->sent['body'] ?? null);
    }

    public function testAnItemWithoutAnEtagIsATransportFailure(): void
    {
        $this->expectException(ApiTransportFailed::class);
        $this->expectExceptionMessageIsOrContains('answered 200 without an ETag.');

        $this->client(self::json(['name' => 'Basil']))->item('v1/me');
    }

    public function testA412ProblemIsAFailedPrecondition(): void
    {
        $exception = $this->failure($this->client(self::problem(412, ['type' => 'version-stale', 'title' => 'Version stale', 'status' => 412])), 'v1/me', 'PATCH');

        self::assertInstanceOf(ApiPreconditionFailed::class, $exception);
        self::assertSame('version-stale', $exception->type());
    }

    public function testA404ProblemIsANotFoundWithItsType(): void
    {
        $exception = $this->failure($this->client(self::problem(404, [
            'type' => 'user-not-found',
            'title' => 'User not found',
            'status' => 404,
            'detail' => 'Principal fe217bf0-b015-58f6-9a73-8385a26fd1e8 has no user record; POST /v1/me/session creates it.',
        ])), 'v1/me');

        self::assertInstanceOf(ApiNotFound::class, $exception);
        self::assertSame('user-not-found', $exception->type());
        self::assertSame(404, $exception->status());
        self::assertSame('User not found', $exception->title());
        self::assertSame('Principal fe217bf0-b015-58f6-9a73-8385a26fd1e8 has no user record; POST /v1/me/session creates it.', $exception->detail());
        self::assertSame([], $exception->violations());
        self::assertSame('GET', $exception->method);
        self::assertSame(self::URL, $exception->url);
        self::assertSame('GET ' . self::URL . ' answered 404 user-not-found: ' . $exception->detail(), $exception->getMessage());
    }

    public function testA422ProblemIsAValidationFailureWithItsViolations(): void
    {
        $exception = $this->failure($this->client(self::problem(422, [
            'type' => 'validation-failed',
            'title' => 'Validation failed',
            'status' => 422,
            'violations' => [
                ['propertyPath' => 'displayName', 'code' => 'd94b19cc-114f-4f44-9cc4-4138e80a87b9', 'message' => 'This value is too long.'],
                ['propertyPath' => 'email', 'code' => null, 'message' => 'This value is not a valid email address.'],
            ],
        ])), 'v1/me/session', 'POST');

        self::assertInstanceOf(ApiValidationFailed::class, $exception);
        self::assertSame('validation-failed', $exception->type());
        self::assertEquals([
            new Violation('displayName', 'This value is too long.', 'd94b19cc-114f-4f44-9cc4-4138e80a87b9'),
            new Violation('email', 'This value is not a valid email address.'),
        ], $exception->violations());
        self::assertSame('POST ' . self::URL . '/session answered 422 validation-failed: Validation failed', $exception->getMessage());
    }

    /**
     * @return iterable<string, array{int, string, class-string<ApiProblemException>}>
     */
    public static function problemStatuses(): iterable
    {
        yield '401' => [401, 'unauthenticated', ApiUnauthenticated::class];
        yield '403' => [403, 'not-a-user', ApiForbidden::class];
        yield '409' => [409, 'conflict', ApiClientError::class];
        yield '400' => [400, 'bad-request', ApiClientError::class];
        yield '500' => [500, 'internal-server-error', ApiServerError::class];
        yield '503' => [503, 'service-unavailable', ApiServerError::class];
    }

    /**
     * @param class-string<ApiProblemException> $class
     */
    #[DataProvider('problemStatuses')]
    public function testAProblemBecomesTheExceptionOfItsStatus(int $status, string $type, string $class): void
    {
        $exception = $this->failure($this->client(self::problem($status, ['type' => $type, 'title' => 'Title', 'status' => $status])), 'v1/me');

        self::assertInstanceOf($class, $exception);
        self::assertSame($type, $exception->type());
        self::assertSame($status, $exception->status());
    }

    public function testAProblemKeepsTheSecondsOfRetryAfter(): void
    {
        $response = new MockResponse('{"type":"too-many-requests","title":"Too Many Requests"}', ['http_code' => 429, 'response_headers' => ['Content-Type' => Problem::CONTENT_TYPE, 'Retry-After' => '90']]);

        $exception = $this->failure($this->client($response), 'v1/me');

        self::assertInstanceOf(ApiClientError::class, $exception);
        self::assertSame(90, $exception->problem->retryAfter);
    }

    public function testTheMediaTypeOfAProblemIsReadWithoutItsParameters(): void
    {
        $response = new MockResponse('{"type":"user-not-found","title":"User not found","status":404}', [
            'http_code' => 404,
            'response_headers' => ['Content-Type' => 'Application/Problem+JSON; charset=utf-8'],
        ]);

        self::assertInstanceOf(ApiNotFound::class, $this->failure($this->client($response), 'v1/me'));
    }

    /**
     * @return iterable<string, array{MockResponse, int}>
     */
    public static function errorsWithoutAProblem(): iterable
    {
        yield 'a 500 page of a framework' => [new MockResponse('<html>Internal Server Error</html>', ['http_code' => 500, 'response_headers' => ['Content-Type' => 'text/html']]), 500];
        yield 'a 502 of a proxy without a type' => [new MockResponse('Bad Gateway', ['http_code' => 502]), 502];
        yield 'a 404 in plain JSON' => [new MockResponse('{"type":"not-found"}', ['http_code' => 404, 'response_headers' => ['Content-Type' => 'application/json']]), 404];
        yield 'a problem that is not JSON' => [new MockResponse('{', ['http_code' => 500, 'response_headers' => ['Content-Type' => Problem::CONTENT_TYPE]]), 500];
        yield 'a problem that is a JSON list' => [new MockResponse('[1]', ['http_code' => 400, 'response_headers' => ['Content-Type' => Problem::CONTENT_TYPE]]), 400];
        yield 'a redirect' => [new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'https://elsewhere.test/']]), 302];
        yield 'a success that is not JSON' => [new MockResponse('<html>', ['http_code' => 200]), 200];
        yield 'a success that is a JSON list' => [new MockResponse('[{"principalId":"x"}]', ['http_code' => 200]), 200];
    }

    #[DataProvider('errorsWithoutAProblem')]
    public function testAnAnswerWithoutAProblemOrAJsonObjectIsATransportFailure(MockResponse $response, int $status): void
    {
        $exception = $this->failure($this->client($response, ['max_redirects' => 0]), 'v1/me');

        self::assertInstanceOf(ApiTransportFailed::class, $exception);
        self::assertSame($status, $exception->status);
        self::assertFalse($exception->timedOut);
        self::assertStringStartsWith('GET ' . self::URL . ' answered ' . $status . ' ', $exception->getMessage());
    }

    public function testATimeoutIsATransportFailure(): void
    {
        $response = new MockResponse((static function (): iterable {
            yield '';
        })());

        $exception = $this->failure($this->client($response, ['timeout' => 0.1]), 'v1/me');

        self::assertInstanceOf(ApiTransportFailed::class, $exception);
        self::assertNull($exception->status);
        self::assertTrue($exception->timedOut);
        self::assertInstanceOf(TransportException::class, $exception->getPrevious());
        self::assertStringContainsStringIgnoringCase('timeout', $exception->getMessage());
        self::assertStringStartsWith('GET ' . self::URL . ' failed: ', $exception->getMessage());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function timeoutsOfTheTransport(): iterable
    {
        yield 'the maximum duration' => ['Max duration was reached for "https://api.test/identity/v1/me".'];
        yield 'an operation of cURL' => ['Operation timed out after 5001 milliseconds with 0 bytes received for "https://api.test/identity/v1/me".'];
        yield 'a connection of cURL' => ['Connection timed out after 2001 milliseconds for "https://api.test/identity/v1/me".'];
        yield 'the code of cURL' => ['Timeout was reached for "https://api.test/identity/v1/me".'];
    }

    #[DataProvider('timeoutsOfTheTransport')]
    public function testATransportFailureThatNamesATimeoutTimedOut(string $error): void
    {
        $exception = $this->failure($this->client(new MockResponse('', ['error' => $error])), 'v1/me');

        self::assertInstanceOf(ApiTransportFailed::class, $exception);
        self::assertTrue($exception->timedOut);
    }

    public function testAFailedConnectionToAUrlThatNamesATimeoutDidNotTimeOut(): void
    {
        $exception = $this->failure($this->client(new MockResponse('', ['error' => 'Failed to connect to api.test port 443 after 3 ms: Could not connect to server for "https://api.test/identity/v1/session-timeout?after=timeout".'])), 'v1/session-timeout?after=timeout');

        self::assertInstanceOf(ApiTransportFailed::class, $exception);
        self::assertFalse($exception->timedOut);
    }

    public function testNoMessageHoldsTheQueryOfTheCall(): void
    {
        $query = ['query' => ['search' => 'sam@example.com']];
        $url = self::URL . '?search=sam@example.com';
        foreach ([
            new MockResponse('', ['error' => sprintf('Could not connect to server for "%s".', $url)]),
            new MockResponse('', ['http_code' => 502]),
            new MockResponse('{"type":"bad-request","title":"Bad Request"}', ['http_code' => 400, 'response_headers' => ['Content-Type' => 'application/problem+json']]),
        ] as $response) {
            $exception = $this->failure($this->client($response), 'v1/me', options: $query);

            self::assertStringStartsWith('GET ' . self::URL . ' ', $exception->getMessage());
            for ($cause = $exception; null !== $cause; $cause = $cause->getPrevious()) {
                self::assertStringNotContainsString('sam', $cause->getMessage());
            }
        }
    }

    public function testAFailedConnectionIsATransportFailure(): void
    {
        $exception = $this->failure($this->client(new MockResponse('', ['error' => 'Could not resolve host: api.test'])), 'v1/me');

        self::assertInstanceOf(ApiTransportFailed::class, $exception);
        self::assertNull($exception->status);
        self::assertFalse($exception->timedOut);
        self::assertStringContainsString('Could not resolve host: api.test', $exception->getMessage());
    }

    public function testGetsAPageOfAListWithTheQueryOfTheCaller(): void
    {
        $page = $this->client(self::json(['items' => [['name' => 'Basil']], 'next' => 'c2', 'previous' => null]))
            ->page('v1/plants', ['query' => ['sort' => '-name', 'cursor' => 'c1']]);

        self::assertEquals(new CursorPage([['name' => 'Basil']], 'c2'), $page);
        self::assertSame('GET', $this->sent['method'] ?? null);
        self::assertSame('https://api.test/identity/v1/plants?sort=-name&cursor=c1', $this->sent['url'] ?? null);
        self::assertSame(['Accept: application/json, application/problem+json'], $this->sent['accept'] ?? null);
    }

    public function testASuccessThatIsNoPageIsATransportFailure(): void
    {
        try {
            $this->client(self::json(['items' => 'none']))->page('v1/plants');
            self::fail('No exception');
        } catch (ApiTransportFailed $exception) {
            self::assertSame(200, $exception->status);
            self::assertSame('https://api.test/identity/v1/plants', $exception->url);
            self::assertStringContainsString('not a page of a list', $exception->getMessage());
        }
    }

    public function testAProblemOfAPageIsTheExceptionOfItsStatus(): void
    {
        $this->expectException(ApiValidationFailed::class);

        $this->client(self::problem(422, ['type' => 'validation-failed', 'title' => 'Validation failed']))->page('v1/plants');
    }

    public function testKeepsTheHeadersOfTheCallerAndAsksForJsonOrAProblem(): void
    {
        $this->client(self::json([]))->request('GET', 'v1/me', ['headers' => ['X-Request' => 'one', 'Accept' => 'text/html']]);

        self::assertSame(['Accept: application/json, application/problem+json'], $this->sent['accept'] ?? null);
        self::assertSame(['X-Request: one'], $this->sent['x-request'] ?? null);
    }

    /**
     * @param array<mixed> $options
     */
    private function client(MockResponse $response, array $options = []): ApiClient
    {
        $transport = new MockHttpClient(function (string $method, string $url, array $sent) use ($response): MockResponse {
            $headers = is_array($sent['normalized_headers'] ?? null) ? $sent['normalized_headers'] : [];
            $this->sent = ['method' => $method, 'url' => $url, 'accept' => $headers['accept'] ?? null, 'x-request' => $headers['x-request'] ?? null,
                'idempotency-key' => $headers['idempotency-key'] ?? null, 'if-match' => $headers['if-match'] ?? null, 'content-type' => $headers['content-type'] ?? null, 'body' => $sent['body'] ?? null];

            return $response;
        }, self::BASE_URI);

        return new ApiClient($transport->withOptions($options));
    }

    /**
     * @return list<mixed> the method, the idempotency key, the version, the content type and the body of the request sent
     */
    private function write(): array
    {
        return array_map(fn(string $part): mixed => $this->sent[$part] ?? null, ['method', 'idempotency-key', 'if-match', 'content-type', 'body']);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function failure(ApiClient $client, string $url, string $method = 'GET', array $options = []): ApiException
    {
        try {
            $client->request($method, $url, $options);
        } catch (ApiException $exception) {
            return $exception;
        } catch (Throwable $other) {
            self::fail(sprintf('%s instead of an ApiException: %s', $other::class, $other->getMessage()));
        }
        self::fail('The call succeeded.');
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function json(array $body): MockResponse
    {
        return new MockResponse(json_encode($body, JSON_THROW_ON_ERROR), ['response_headers' => ['Content-Type' => 'application/json']]);
    }

    /**
     * @param array<string, mixed> $members
     */
    private static function problem(int $status, array $members): MockResponse
    {
        return new MockResponse(json_encode($members, JSON_THROW_ON_ERROR), ['http_code' => $status, 'response_headers' => ['Content-Type' => Problem::CONTENT_TYPE]]);
    }
}
