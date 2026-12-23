<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Access\Infrastructure\Http;

use GardenManager\Platform\ApiClient\Exception\ApiTransportFailed;
use GardenManager\Web\Access\Application\View\Member;
use GardenManager\Web\Access\Infrastructure\Http\HttpMemberApi;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[CoversClass(HttpMemberApi::class)]
final class HttpMemberApiTest extends TestCase
{
    private const string BASE_URI = 'https://api.test/identity/';
    private const string TENANT = '01JF3Q7X8Y9Z0A1B2C3D4E5F6G';
    private const string SAM = '7c1f4a52-93d6-5e08-b1a7-2f6d8c0e4b39';
    private const string KIM = '0e3b9d17-4c68-5af2-9d35-8b7a1c2e6f40';

    public function testReadsTheOwnersOncePerRequestUntilTheyChangeAndSendsEachChange(): void
    {
        $requests = [];
        $api = new HttpMemberApi(new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $key = is_array($options['normalized_headers'] ?? null) ? $options['normalized_headers']['idempotency-key'] ?? null : null;
            $requests[] = [$method, substr($url, strlen(self::BASE_URI . 'v1/tenants/' . self::TENANT)), $options['body'] ?? '', $key];

            return 'GET' === $method ? new JsonMockResponse(['owners' => [['userId' => self::SAM, 'displayName' => 'Sam Moss', 'email' => null]]]) : new MockResponse('', ['http_code' => 204]);
        }, self::BASE_URI));
        [$tenant, $sam, $kim] = [Ulid::fromString(self::TENANT), Uuid::fromString(self::SAM), Uuid::fromString(self::KIM)];

        self::assertEquals([new Member($sam, 'Sam Moss', null)], $api->owners($tenant));
        $api->owners($tenant);
        $api->promote($tenant, $kim);
        $api->owners($tenant);
        $api->demote($tenant, $sam);
        $api->transfer($tenant, $sam, $kim, 'key-1');

        self::assertSame([
            ['GET', '/owners', '', null],
            ['PUT', '/owners/' . self::KIM, '', null],
            ['GET', '/owners', '', null],
            ['DELETE', '/owners/' . self::SAM, '', null],
            ['POST', '/transfer-ownership', sprintf('{"fromUserId":"%s","toUserId":"%s"}', self::SAM, self::KIM), ['Idempotency-Key: key-1']],
        ], $requests);
    }

    public function testAnAnswerWithoutAListOfOwnersIsAFailedCall(): void
    {
        $api = new HttpMemberApi(new MockHttpClient(new JsonMockResponse(['owners' => null]), self::BASE_URI));

        $this->expectException(ApiTransportFailed::class);
        $api->owners(Ulid::fromString(self::TENANT));
    }
}
