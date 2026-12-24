<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Identity\Infrastructure\Http;

use GardenManager\Platform\ApiClient\Exception\ApiTransportFailed;
use GardenManager\Web\Identity\Application\View\CurrentUser;
use GardenManager\Web\Identity\Infrastructure\Http\HttpIdentityApi;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

#[CoversClass(HttpIdentityApi::class)]
#[CoversClass(CurrentUser::class)]
final class HttpIdentityApiTest extends TestCase
{
    private const string BASE_URI = 'https://api.test/identity/';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';

    public function testReadsTheUserRecordOfMeOfTheLoginHookAndOfTheRenewal(): void
    {
        $calls = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$calls): JsonMockResponse {
            $calls[] = $method . ' ' . $url;

            return new JsonMockResponse(['principalId' => self::PRINCIPAL_ID, 'displayName' => 'Alice Example', 'email' => null]);
        }, self::BASE_URI);
        $api = new HttpIdentityApi($client);

        $expected = new CurrentUser(self::PRINCIPAL_ID, 'Alice Example', null);
        self::assertEquals($expected, $api->startSession());
        self::assertEquals($expected, $api->renewSession());
        self::assertEquals($expected, $api->me());
        self::assertSame(['POST ' . self::BASE_URI . 'v1/me/session', 'PUT ' . self::BASE_URI . 'v1/me/session', 'GET ' . self::BASE_URI . 'v1/me'], $calls);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function bodiesThatAreNoUser(): iterable
    {
        yield 'without a principal id' => [['displayName' => 'Alice Example', 'email' => null]];
        yield 'with an empty principal id' => [['principalId' => '', 'displayName' => null, 'email' => null]];
        yield 'with a principal id that is not text' => [['principalId' => 42, 'displayName' => null, 'email' => null]];
        yield 'with a display name that is not text' => [['principalId' => self::PRINCIPAL_ID, 'displayName' => ['Alice'], 'email' => null]];
        yield 'with an email that is not text' => [['principalId' => self::PRINCIPAL_ID, 'displayName' => null, 'email' => false]];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('bodiesThatAreNoUser')]
    public function testABodyThatIsNoUserRecordIsATransportFailure(array $body): void
    {
        $api = new HttpIdentityApi(new MockHttpClient(new JsonMockResponse($body), self::BASE_URI));

        $this->expectException(ApiTransportFailed::class);
        $this->expectExceptionMessageIsOrContains('GET v1/me answered 200 with a body that is not a user record.');
        $api->me();
    }
}
