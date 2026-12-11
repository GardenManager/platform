<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Unit\Http;

use GardenManager\Platform\Observability\Http\TraceContextHttpClient;
use GardenManager\Platform\Observability\Trace\TraceContext;
use GardenManager\Platform\Observability\Trace\TraceParent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(TraceContextHttpClient::class)]
final class TraceContextHttpClientTest extends TestCase
{
    private const string TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const string PARENT_ID = '00f067aa0ba902b7';

    /** @var list<array<string, list<string>>> */
    private array $sent = [];

    public function testEveryRequestCarriesAChildOfTheContextAndItsState(): void
    {
        $client = new TraceContextHttpClient($this->transport(), self::context('vendor=value'));

        $client->request('GET', 'https://api.test/first', ['headers' => ['Accept' => 'application/json']])->getStatusCode();
        $client->request('POST', 'https://api.test/second', ['headers' => ['Accept: application/json']])->getStatusCode();

        self::assertCount(2, $this->sent);
        $parentIds = [];
        foreach ($this->sent as $headers) {
            $traceParent = TraceParent::fromHeader($headers['traceparent'][0] ?? '');
            self::assertNotNull($traceParent);
            self::assertSame(self::TRACE_ID, $traceParent->traceId);
            self::assertNotSame(self::PARENT_ID, $traceParent->parentId);
            self::assertTrue($traceParent->isSampled());
            self::assertSame(['vendor=value'], $headers['tracestate'] ?? null);
            self::assertSame(['application/json'], $headers['accept'] ?? null);
            $parentIds[] = $traceParent->parentId;
        }
        self::assertNotSame($parentIds[0], $parentIds[1]);
    }

    public function testSendsNoStateWhenThereIsNone(): void
    {
        new TraceContextHttpClient($this->transport(), self::context(null))->request('GET', 'https://api.test/')->getStatusCode();

        self::assertArrayHasKey('traceparent', $this->sent[0] ?? []);
        self::assertArrayNotHasKey('tracestate', $this->sent[0]);
    }

    public function testAClientWithOtherOptionsStillCarriesTheContext(): void
    {
        $client = new TraceContextHttpClient($this->transport(), self::context(null))->withOptions(['base_uri' => 'https://api.test/']);

        $client->request('GET', 'v1/me')->getStatusCode();

        self::assertArrayHasKey('traceparent', $this->sent[0] ?? []);
    }

    private function transport(): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $headers = $options['normalized_headers'] ?? [];
            $values = [];
            foreach (is_array($headers) ? $headers : [] as $name => $lines) {
                foreach (is_array($lines) ? $lines : [] as $line) {
                    $values[(string) $name][] = (string) preg_replace('/^[^:]+:\s*/', '', is_string($line) ? $line : '');
                }
            }
            $this->sent[] = $values;

            return new MockResponse('{}');
        });
    }

    private static function context(?string $state): TraceContext
    {
        return new readonly class ($state) implements TraceContext {
            public function __construct(private ?string $state) {}

            public function traceParent(): TraceParent
            {
                return new TraceParent('4bf92f3577b34da6a3ce929d0e0e4736', '00f067aa0ba902b7', TraceParent::SAMPLED);
            }

            public function traceState(): ?string
            {
                return $this->state;
            }
        };
    }
}
