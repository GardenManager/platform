<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Access\Infrastructure\Http;

use GardenManager\Platform\ApiClient\Exception\ApiTransportFailed;
use GardenManager\Web\Access\Application\View\Group;
use GardenManager\Web\Access\Application\View\GroupMember;
use GardenManager\Web\Access\Application\View\GroupMembers;
use GardenManager\Web\Access\Application\View\Groups;
use GardenManager\Web\Access\Application\View\Member;
use GardenManager\Web\Access\Infrastructure\Http\HttpGroupApi;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[CoversClass(HttpGroupApi::class)]
final class HttpGroupApiTest extends TestCase
{
    private const string BASE_URI = 'https://api.test/identity/';
    private const string TENANT = '01JF3Q7X8Y9Z0A1B2C3D4E5F6G';
    private const string GROUP = '01JF3Q7X8Y9Z0A1B2C3D4E5G1A';
    private const string USER = '7c1f4a52-93d6-5e08-b1a7-2f6d8c0e4b39';
    private const string ETAG = '"4"';
    private const array ITEM = ['id' => self::GROUP, 'tenantId' => self::TENANT, 'name' => 'Pruners', 'description' => 'In winter.', 'memberCount' => 2];
    private const array PERSON = ['userId' => self::USER, 'displayName' => 'Sam Moss', 'email' => null, 'role' => 'member', 'origin' => 'claim'];

    /** @var list<array{string, string, string}> the method, the path below the base URI and the body of each request */
    private array $requests = [];

    /** @var list<string> the idempotency keys and the versions that the requests name */
    private array $guards = [];

    public function testReadsTheGroupsAndTheirMembersPageByPage(): void
    {
        $group = new Group(Ulid::fromString(self::GROUP), 'Pruners', 'In winter.', 2);
        $people = new GroupMembers([new GroupMember(new Member(Uuid::fromString(self::USER), 'Sam Moss', null), 'claim')], 'a1');
        $api = $this->api(static fn(string $path): array => match (true) {
            str_contains($path, 'members') => ['items' => [self::PERSON], 'next' => 'a1', 'previous' => null],
            str_ends_with($path, self::GROUP) => self::ITEM,
            default => ['items' => [self::ITEM], 'next' => null, 'previous' => 'b0'],
        });
        [$tenantId, $groupId] = [Ulid::fromString(self::TENANT), Ulid::fromString(self::GROUP)];

        self::assertEquals(new Groups([$group], null, 'b0'), $api->groups($tenantId, 'a0'));
        self::assertEquals(new Group($groupId, 'Pruners', 'In winter.', 2, self::ETAG), $api->group($tenantId, $groupId));
        self::assertEquals($people, $api->members($tenantId, $groupId));
        self::assertEquals($people, $api->members($tenantId, $groupId, 'a1'));

        $groups = 'v1/tenants/' . self::TENANT . '/groups';
        self::assertSame([$groups . '?cursor=a0', $groups . '/' . self::GROUP, $groups . '/' . self::GROUP . '/members', $groups . '/' . self::GROUP . '/members?cursor=a1'], array_column($this->requests, 1));
    }

    public function testReadsThePageOfAListLastReadOncePerRequestUntilAGroupChanges(): void
    {
        $api = $this->api(static fn(string $path): array => ['items' => [self::PERSON], 'next' => null, 'previous' => null]);
        [$tenantId, $groupId, $user] = [Ulid::fromString(self::TENANT), Ulid::fromString(self::GROUP), Uuid::fromString(self::USER)];
        $candidates = 'v1/tenants/' . self::TENANT . '/members?notInGroup=' . self::GROUP;

        self::assertEquals($api->candidates($tenantId, $groupId), $api->candidates($tenantId, $groupId, ''));
        $api->candidates($tenantId, $groupId, 'a1');
        self::assertSame([$candidates, $candidates . '&cursor=a1'], array_column($this->requests, 1));

        foreach ([static fn() => $api->addMember($tenantId, $groupId, $user), static fn() => $api->removeMember($tenantId, $groupId, $user), $api->reset(...)] as $forget) {
            $forget();
            $api->candidates($tenantId, $groupId, 'a1');
            $api->candidates($tenantId, $groupId, 'a1');
        }
        self::assertSame(['GET', 'GET', 'PUT', 'GET', 'DELETE', 'GET', 'GET'], array_column($this->requests, 0));
    }

    public function testSendsEachChange(): void
    {
        $api = $this->api(static fn(string $path): array => self::ITEM);
        [$tenantId, $groupId, $user] = [Ulid::fromString(self::TENANT), Ulid::fromString(self::GROUP), Uuid::fromString(self::USER)];

        self::assertTrue($api->create($tenantId, 'Pruners', 'In winter.', 'key-1')->equals($groupId));
        $api->change($tenantId, $groupId, self::ETAG, 'Orchard', '');
        $api->addMember($tenantId, $groupId, $user);
        $api->removeMember($tenantId, $groupId, $user);
        $api->delete($tenantId, $groupId, false);
        $api->delete($tenantId, $groupId, true);

        $groups = 'v1/tenants/' . self::TENANT . '/groups';
        $group = $groups . '/' . self::GROUP;
        self::assertSame([
            ['POST', $groups, '{"name":"Pruners","description":"In winter."}'],
            ['PATCH', $group, '{"name":"Orchard","description":""}'],
            ['PUT', $group . '/members/' . self::USER, ''],
            ['DELETE', $group . '/members/' . self::USER, ''],
            ['DELETE', $group, ''],
            ['DELETE', $group . '?confirm=true', ''],
        ], $this->requests);
        self::assertSame(['Idempotency-Key: key-1', 'If-Match: "4"'], $this->guards);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, callable(HttpGroupApi, Ulid, Ulid): mixed}>
     */
    public static function answersOfAnotherShape(): iterable
    {
        $group = static fn(HttpGroupApi $api, Ulid $tenant, Ulid $group): Group => $api->group($tenant, $group);
        $members = static fn(HttpGroupApi $api, Ulid $tenant, Ulid $group): GroupMembers => $api->members($tenant, $group);
        yield 'a group with an id that is no ULID' => [[...self::ITEM, 'id' => 'pruners'], $group];
        yield 'a group without a name' => [array_diff_key(self::ITEM, ['name' => 0]), $group];
        yield 'a group without its number of members' => [[...self::ITEM, 'memberCount' => '2'], $group];
        yield 'a member without a principal id' => [['items' => [[...self::PERSON, 'userId' => 'sam']], 'next' => null, 'previous' => null], $members];
        yield 'a member whose email is no text' => [['items' => [[...self::PERSON, 'email' => 1]], 'next' => null, 'previous' => null], $members];
    }

    /**
     * @param array<string, mixed>                       $answer
     * @param callable(HttpGroupApi, Ulid, Ulid): mixed $call
     */
    #[DataProvider('answersOfAnotherShape')]
    public function testAnAnswerOfAnotherShapeIsATransportFailure(array $answer, callable $call): void
    {
        $this->expectException(ApiTransportFailed::class);

        $call($this->api(static fn(string $path): array => $answer), Ulid::fromString(self::TENANT), Ulid::fromString(self::GROUP));
    }

    /**
     * @param callable(string): array<string, mixed> $answer the JSON object that answers a GET, a POST or a PATCH of a path
     */
    private function api(callable $answer): HttpGroupApi
    {
        return new HttpGroupApi(new MockHttpClient(function (string $method, string $url, array $options) use ($answer): MockResponse {
            $path = substr($url, strlen(self::BASE_URI));
            $body = $options['body'] ?? '';
            $this->requests[] = [$method, $path, is_string($body) ? $body : '?'];
            $headers = is_array($options['normalized_headers'] ?? null) ? $options['normalized_headers'] : [];
            foreach (['idempotency-key', 'if-match'] as $name) {
                $line = is_array($headers[$name] ?? null) ? $headers[$name][0] ?? null : null;
                if (is_string($line)) {
                    $this->guards[] = $line;
                }
            }

            return in_array($method, ['PUT', 'DELETE'], true)
                ? new MockResponse('', ['http_code' => 204])
                : new JsonMockResponse($answer($path), ['http_code' => 'POST' === $method ? 201 : 200, 'response_headers' => ['ETag' => self::ETAG]]);
        }, self::BASE_URI));
    }
}
