<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Unit\Testing;

use GardenManager\Platform\Authz\Testing\RecordingHttpClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(RecordingHttpClient::class)]
final class RecordingHttpClientTest extends TestCase
{
    public function testRecordsEveryRequestAndSendsIt(): void
    {
        $client = new RecordingHttpClient(new MockHttpClient(static fn(): MockResponse => new MockResponse('{"allowed":true}')));

        $response = $client->withOptions(['timeout' => 1.0])->request('POST', 'http://openfga:8080/stores/x/check', ['json' => ['consistency' => 'HIGHER_CONSISTENCY']]);

        self::assertSame('{"allowed":true}', $response->getContent());
        self::assertSame([], $client->requests, 'withOptions() records in its own copy');
        $client->request('GET', 'http://openfga:8080/healthz');
        self::assertSame([['method' => 'GET', 'url' => 'http://openfga:8080/healthz', 'json' => null]], $client->requests);
    }

    public function testRunsWhatATestGivesItWithEachRequestBeforeItIsSent(): void
    {
        $sent = [];
        $client = new RecordingHttpClient(new MockHttpClient(static function () use (&$sent): MockResponse {
            $sent[] = 'sent';

            return new MockResponse();
        }));
        $client->before = static function (string $url, mixed $json) use (&$sent): void {
            $sent[] = [$url, $json];
        };

        $client->request('POST', 'http://openfga:8080/stores/x/write', ['json' => ['writes' => []]]);

        self::assertSame([['http://openfga:8080/stores/x/write', ['writes' => []]], 'sent'], $sent);
    }
}
