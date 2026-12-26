<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Unit;

use GardenManager\Platform\Authz\Consistency;
use GardenManager\Platform\Authz\Exception\OpenFgaException;
use GardenManager\Platform\Authz\Exception\OpenFgaRequestRefused;
use GardenManager\Platform\Authz\Exception\OpenFgaUnavailable;
use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\OpenFgaSettings;
use GardenManager\Platform\Authz\TupleFilter;
use GardenManager\Platform\Authz\TupleKey;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(OpenFgaClient::class)]
#[CoversClass(OpenFgaUnavailable::class)]
#[CoversClass(OpenFgaRequestRefused::class)]
final class OpenFgaClientTest extends TestCase
{
    private const string STORE = '01KAAAAAAAAAAAAAAAAAAAAAAA';
    private const string MODEL = '01KBBBBBBBBBBBBBBBBBBBBBBB';

    /** @var list<array{method: string, url: string, body: array<array-key, mixed>, timeout: mixed, maxDuration: mixed}> */
    private array $requests = [];

    public function testCheckAsksForTheTupleInThePinnedModelWithItsConsistency(): void
    {
        $client = $this->client(new MockResponse('{"allowed":true,"resolution":""}'), new MockResponse('{"allowed":false}'));

        self::assertTrue($client->check(new TupleKey('user:alice', 'can_view_tenant', 'tenant:t1')));
        self::assertFalse($client->check(new TupleKey('user:bob', 'can_view_tenant', 'tenant:t1'), Consistency::HigherConsistency));

        self::assertSame('POST', $this->request(0)['method']);
        self::assertSame('http://openfga:8080/stores/' . self::STORE . '/check', $this->request(0)['url']);
        self::assertSame([
            'authorization_model_id' => self::MODEL,
            'tuple_key' => ['user' => 'user:alice', 'relation' => 'can_view_tenant', 'object' => 'tenant:t1'],
            'consistency' => 'MINIMIZE_LATENCY',
        ], $this->request(0)['body']);
        self::assertSame('HIGHER_CONSISTENCY', $this->request(1)['body']['consistency'] ?? null);
        self::assertSame(1.5, $this->request(0)['timeout']);
        self::assertSame(1.5, $this->request(0)['maxDuration']);
    }

    public function testEveryCallCarriesThePresharedKeyOfAServerThatAsksForOne(): void
    {
        $sent = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $headers = is_array($options['normalized_headers'] ?? null) ? $options['normalized_headers'] : [];
            $sent[] = $headers['authorization'] ?? null;

            return new MockResponse('{"allowed":true,"result":{"0":{"allowed":true}},"tuples":[]}');
        });
        $tuple = new TupleKey('user:alice', 'can_view_tenant', 'tenant:t1');
        $client = new OpenFgaClient($http, new OpenFgaSettings('http://openfga:8080', self::STORE, self::MODEL, apiToken: 's3cret'));
        $client->check($tuple);
        $client->batchCheck([$tuple]);
        $client->write([$tuple]);
        $client->read();

        new OpenFgaClient($http, new OpenFgaSettings('http://openfga:8080', self::STORE, self::MODEL))->check($tuple);

        self::assertSame([...array_fill(0, 4, ['Authorization: Bearer s3cret']), null], $sent);
    }

    public function testACheckAnswerWithoutABooleanAllowedIsUnavailable(): void
    {
        $this->expectException(OpenFgaUnavailable::class);
        $this->expectExceptionMessageIsOrContains('without a boolean allowed');

        $this->client(new MockResponse('{"allowed":"yes"}'))->check(new TupleKey('user:alice', 'member', 'tenant:t1'));
    }

    public function testBatchCheckSendsAtMostFiftyChecksARequestAndAnswersInTheOrderOfTheTuples(): void
    {
        $tuples = [];
        for ($index = 0; $index < 120; ++$index) {
            $tuples[] = new TupleKey('user:u' . $index, 'can_view_tenant', 'tenant:t1');
        }
        $answer = static function (int $count, int $offset): MockResponse {
            $result = [];
            for ($index = $count - 1; $index >= 0; --$index) {
                $result[(string) $index] = ['allowed' => 0 === ($offset + $index) % 2];
            }

            return new MockResponse((string) json_encode(['result' => $result]));
        };
        $client = $this->client($answer(50, 0), $answer(50, 50), $answer(20, 100));

        $allowed = $client->batchCheck($tuples, Consistency::HigherConsistency);

        self::assertSame(array_map(static fn(int $index): bool => 0 === $index % 2, range(0, 119)), $allowed);
        self::assertCount(3, $this->requests);
        self::assertSame('http://openfga:8080/stores/' . self::STORE . '/batch-check', $this->request(0)['url']);
        self::assertSame(self::MODEL, $this->request(0)['body']['authorization_model_id'] ?? null);
        self::assertSame('HIGHER_CONSISTENCY', $this->request(0)['body']['consistency'] ?? null);
        $checks = $this->request(2)['body']['checks'] ?? null;
        self::assertIsArray($checks);
        self::assertCount(20, $checks);
        self::assertSame(['tuple_key' => ['user' => 'user:u100', 'relation' => 'can_view_tenant', 'object' => 'tenant:t1'], 'correlation_id' => '0'], $checks[0] ?? null);
        $last = $checks[19] ?? null;
        self::assertIsArray($last);
        self::assertSame('19', $last['correlation_id'] ?? null);
    }

    public function testBatchCheckOfNoTupleSendsNothing(): void
    {
        self::assertSame([], $this->client()->batchCheck([]));
        self::assertSame([], $this->requests);
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>, class-string<OpenFgaException>, string}>
     */
    public static function failedBatchItems(): iterable
    {
        yield 'an input error' => [['error' => ['input_error' => 'validation_error', 'message' => 'invalid relation']], OpenFgaRequestRefused::class, 'refused with 200 validation_error: invalid relation'];
        yield 'an internal error' => [['error' => ['internal_error' => 'deadline_exceeded', 'message' => 'too slow']], OpenFgaUnavailable::class, 'answered 200 deadline_exceeded: too slow'];
        yield 'no result' => [[], OpenFgaUnavailable::class, 'without the result of a check'];
    }

    /**
     * @param array<array-key, mixed>          $item
     * @param class-string<OpenFgaException> $exception
     */
    #[DataProvider('failedBatchItems')]
    public function testOneFailedCheckFailsTheBatchAndCancelsTheOtherRequests(array $item, string $exception, string $message): void
    {
        $tuples = array_fill(0, 60, new TupleKey('user:alice', 'can_view_tenant', 'tenant:t1'));
        $first = array_fill(0, 50, ['allowed' => true]);
        $first[7] = $item;
        // Unread and not canceled, a response of an error status throws when it is destroyed.
        $client = $this->client(new MockResponse((string) json_encode(['result' => $first])), new MockResponse('{"code":"internal_error"}', ['http_code' => 500]));

        try {
            $client->batchCheck($tuples);
            self::fail('A batch with a failed check passed.');
        } catch (OpenFgaException $failure) {
            self::assertInstanceOf($exception, $failure);
            self::assertStringContainsString($message, $failure->getMessage());
            self::assertSame('BatchCheck', $failure->operation);
        }
    }

    public function testWriteIgnoresExistingTuplesAndMissingDeletesInThePinnedModel(): void
    {
        $client = $this->client(new MockResponse('{}'));

        $client->write([new TupleKey('user:alice', 'member', 'tenant:t1')], [new TupleKey('user:bob', 'member', 'tenant:t1')]);

        self::assertSame('http://openfga:8080/stores/' . self::STORE . '/write', $this->request(0)['url']);
        self::assertSame([
            'authorization_model_id' => self::MODEL,
            'writes' => ['tuple_keys' => [['user' => 'user:alice', 'relation' => 'member', 'object' => 'tenant:t1']], 'on_duplicate' => 'ignore'],
            'deletes' => ['tuple_keys' => [['user' => 'user:bob', 'relation' => 'member', 'object' => 'tenant:t1']], 'on_missing' => 'ignore'],
        ], $this->request(0)['body']);
    }

    public function testWriteSendsOnlyThePartsItHasAndNothingWithoutTuples(): void
    {
        $client = $this->client(new MockResponse('{}'));

        $client->write();
        $client->write(deletes: [new TupleKey('user:bob', 'member', 'tenant:t1')]);

        self::assertCount(1, $this->requests);
        self::assertArrayNotHasKey('writes', $this->request(0)['body']);
        self::assertArrayHasKey('deletes', $this->request(0)['body']);
    }

    public function testReadSendsTheFilterAndReturnsThePageWithItsToken(): void
    {
        $client = $this->client(
            new MockResponse('{"tuples":[{"key":{"user":"user:alice","relation":"member","object":"tenant:t1","condition":null},"timestamp":"2026-12-20T12:00:00Z"}],"continuation_token":"next"}'),
            new MockResponse('{"tuples":[],"continuation_token":""}'),
        );

        $page = $client->read(new TupleFilter('tenant:t1', 'member'), 1, null, Consistency::HigherConsistency);
        $last = $client->read(null, 100, 'next');

        self::assertEquals([new TupleKey('user:alice', 'member', 'tenant:t1')], $page->tuples);
        self::assertSame('next', $page->continuationToken);
        self::assertSame([], $last->tuples);
        self::assertNull($last->continuationToken);
        self::assertSame('http://openfga:8080/stores/' . self::STORE . '/read', $this->request(0)['url']);
        self::assertSame(['page_size' => 1, 'consistency' => 'HIGHER_CONSISTENCY', 'tuple_key' => ['object' => 'tenant:t1', 'relation' => 'member']], $this->request(0)['body']);
        self::assertSame(['page_size' => 100, 'consistency' => 'MINIMIZE_LATENCY', 'continuation_token' => 'next'], $this->request(1)['body']);
    }

    public function testReadRefusesAPageSizeOutsideOneToAHundred(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->client()->read(pageSize: 101);
    }

    public function testAReadTupleWithoutItsPartsIsUnavailable(): void
    {
        $this->expectException(OpenFgaUnavailable::class);

        $this->client(new MockResponse('{"tuples":[{"key":{"user":"user:alice"}}]}'))->read();
    }

    /**
     * @return iterable<string, array{MockResponse, class-string<OpenFgaException>, string}>
     */
    public static function failures(): iterable
    {
        $error = static fn(int $status, string $code): MockResponse => new MockResponse((string) json_encode(['code' => $code, 'message' => 'the message']), ['http_code' => $status]);

        yield 'a validation error' => [$error(400, 'validation_error'), OpenFgaRequestRefused::class, 'The OpenFGA Check was refused with 400 validation_error: the message'];
        yield 'an unknown store' => [$error(404, 'store_id_not_found'), OpenFgaRequestRefused::class, 'refused with 404 store_id_not_found'];
        yield 'a conflict' => [$error(409, 'conflict'), OpenFgaRequestRefused::class, 'refused with 409 conflict'];
        yield 'an aborted transaction' => [$error(409, 'aborted'), OpenFgaUnavailable::class, 'The OpenFGA Check answered 409 aborted: the message'];
        yield 'throttling' => [$error(422, 'throttled_timeout_error'), OpenFgaUnavailable::class, 'answered 422 throttled_timeout_error'];
        yield 'too many requests' => [$error(429, 'resource_exhausted'), OpenFgaUnavailable::class, 'answered 429 resource_exhausted'];
        yield 'an internal error' => [$error(500, 'internal_error'), OpenFgaUnavailable::class, 'answered 500 internal_error'];
        yield 'a gateway error without a body' => [new MockResponse('<html>Bad Gateway</html>', ['http_code' => 502]), OpenFgaUnavailable::class, 'answered 502 without an OpenFGA error'];
        yield 'an error without a code' => [new MockResponse('{"message":"no code"}', ['http_code' => 400]), OpenFgaUnavailable::class, 'answered 400 without an OpenFGA error'];
        yield 'a success that is no JSON object' => [new MockResponse('[true]'), OpenFgaUnavailable::class, 'answered 200 with a body that is not a JSON object'];
        yield 'a failed connection' => [new MockResponse('', ['error' => 'Could not resolve host: openfga']), OpenFgaUnavailable::class, 'The OpenFGA Check failed: Could not resolve host: openfga'];
    }

    /**
     * @param class-string<OpenFgaException> $exception
     */
    #[DataProvider('failures')]
    public function testAFailureIsTheExceptionOfItsKind(MockResponse $response, string $exception, string $message): void
    {
        try {
            $this->client($response)->check(new TupleKey('user:alice', 'member', 'tenant:t1'));
            self::fail('A failed check passed.');
        } catch (OpenFgaException $failure) {
            self::assertInstanceOf($exception, $failure);
            self::assertStringContainsString($message, $failure->getMessage());
            self::assertSame('Check', $failure->operation);
        }
    }

    public function testARefusalCarriesItsStatusAndCode(): void
    {
        try {
            $this->client(new MockResponse('{"code":"validation_error","message":"m"}', ['http_code' => 400]))->write([new TupleKey('user:alice', 'owner', 'tenant:t1')]);
            self::fail('A refused write passed.');
        } catch (OpenFgaRequestRefused $refused) {
            self::assertSame(400, $refused->status);
            self::assertSame('validation_error', $refused->errorCode);
            self::assertSame('Write', $refused->operation);
        }
    }

    public function testAnIdleTimeoutIsUnavailableAndTimedOut(): void
    {
        try {
            $this->client(new MockResponse((static function (): iterable {
                yield '';
            })()))->check(new TupleKey('user:alice', 'member', 'tenant:t1'));
            self::fail('A check that timed out passed.');
        } catch (OpenFgaUnavailable $failure) {
            self::assertTrue($failure->timedOut);
            self::assertNull($failure->status);
        }
    }

    public function testAMaximumDurationIsTimedOut(): void
    {
        try {
            $this->client(new MockResponse('', ['error' => 'Max duration was reached for "http://openfga:8080/stores/x/check".']))->check(new TupleKey('user:alice', 'member', 'tenant:t1'));
            self::fail('A check that reached its maximum duration passed.');
        } catch (OpenFgaUnavailable $failure) {
            self::assertTrue($failure->timedOut);
        }
    }

    /**
     * @return array{method: string, url: string, body: array<array-key, mixed>, timeout: mixed, maxDuration: mixed}
     */
    private function request(int $index): array
    {
        return $this->requests[$index] ?? self::fail(sprintf('No request %d was sent.', $index));
    }

    private function client(MockResponse ...$responses): OpenFgaClient
    {
        $responses = array_values($responses);
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $body = json_decode(is_string($options['body'] ?? null) ? $options['body'] : '', true);
            $this->requests[] = ['method' => $method, 'url' => $url, 'body' => is_array($body) ? $body : [], 'timeout' => $options['timeout'] ?? null, 'maxDuration' => $options['max_duration'] ?? null];

            return array_shift($responses) ?? throw new InvalidArgumentException('No response is left for ' . $url);
        });

        return new OpenFgaClient($http, new OpenFgaSettings('http://openfga:8080/', self::STORE, self::MODEL, 1.5));
    }
}
