<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Access\Infrastructure\Http;

use DateTimeImmutable;
use GardenManager\Platform\ApiClient\Exception\ApiTransportFailed;
use GardenManager\Web\Access\Application\View\Invitation;
use GardenManager\Web\Access\Application\View\Invitations;
use GardenManager\Web\Access\Application\View\Member;
use GardenManager\Web\Access\Infrastructure\Http\HttpTenantInvitationApi;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[CoversClass(HttpTenantInvitationApi::class)]
#[CoversClass(Invitation::class)]
#[CoversClass(Invitations::class)]
final class HttpTenantInvitationApiTest extends TestCase
{
    private const string BASE_URI = 'https://api.test/identity/';
    private const string TENANT = '01JF3Q7X8Y9Z0A1B2C3D4E5F6G';
    private const string INVITATION = '01JF3Q7X8Y9Z0A1B2C3D4E5J1A';
    private const string INVITER = '9b2f6c3e-5d41-5a7b-8c90-1e2d3f4a5b6c';
    private const string PATH = 'v1/tenants/' . self::TENANT . '/invitations';
    private const array ITEM = [
        'id' => self::INVITATION, 'tenantId' => self::TENANT, 'email' => 'jo@example.com', 'status' => 'pending', 'inviterId' => self::INVITER,
        'inviterName' => 'Alex Gardener', 'inviterEmail' => null, 'createdAt' => '2026-12-23T10:00:00+00:00', 'expiresAt' => '2026-12-30T10:00:00+00:00',
    ];

    /** @var list<array{string, string, string, string}> the method, the path below the base URI, the key and the body of each request */
    private array $requests = [];

    public function testReadsAPageOfTheInvitationsOncePerRequestUntilOneChanges(): void
    {
        $api = $this->api(['items' => [self::ITEM, ['email' => null, 'status' => 'revoked', 'inviterName' => null] + self::ITEM], 'next' => 'a1', 'previous' => null]);
        [$tenant, $created, $expires] = [Ulid::fromString(self::TENANT), new DateTimeImmutable('2026-12-23T10:00:00+00:00'), new DateTimeImmutable('2026-12-30T10:00:00+00:00')];
        $invitation = static fn(?string $email, string $status, ?string $inviter): Invitation => new Invitation(Ulid::fromString(self::INVITATION), $email, $status, new Member(Uuid::fromString(self::INVITER), $inviter, null), $created, $expires);

        $page = $api->invitations($tenant, Invitation::OPEN);

        self::assertEquals(new Invitations([$invitation('jo@example.com', 'pending', 'Alex Gardener'), $invitation(null, 'revoked', null)], 'a1', null), $page);
        self::assertSame([true, false], array_map(static fn(Invitation $listed): bool => $listed->isOpen(), $page->items));
        $api->invitations($tenant, Invitation::OPEN);
        $api->invitations($tenant, Invitation::CLOSED, 'a1');
        $api->revoke($tenant, Ulid::fromString(self::INVITATION), 'key-1');
        $api->invitations($tenant, Invitation::OPEN);
        $api->reset();
        $api->invitations($tenant, Invitation::OPEN);
        self::assertSame([self::PATH . '?state=open', self::PATH . '?state=closed&cursor=a1', self::PATH . '/' . self::INVITATION . '/revoke', self::PATH . '?state=open', self::PATH . '?state=open'], array_column($this->requests, 1));
    }

    public function testSendsEachActionWithItsKeyAndTheAddressInTheBodyOnly(): void
    {
        $api = $this->api(self::ITEM);
        [$tenant, $invitation] = [Ulid::fromString(self::TENANT), Ulid::fromString(self::INVITATION)];

        $api->invite($tenant, 'jo@example.com', 'key-1');
        $api->resend($tenant, $invitation, 'key-2');
        $api->revoke($tenant, $invitation, 'key-3');

        self::assertSame([
            ['POST', self::PATH, 'Idempotency-Key: key-1', '{"email":"jo@example.com"}'],
            ['POST', self::PATH . '/' . self::INVITATION . '/resend', 'Idempotency-Key: key-2', '{}'],
            ['POST', self::PATH . '/' . self::INVITATION . '/revoke', 'Idempotency-Key: key-3', '{}'],
        ], $this->requests);
    }

    /**
     * @param array<string, mixed> $wrong
     */
    #[TestWith([['id' => 'one']])]
    #[TestWith([['email' => 7]])]
    #[TestWith([['status' => null]])]
    #[TestWith([['expiresAt' => 'tomorrow']])]
    #[TestWith([['createdAt' => null]])]
    #[TestWith([['inviterId' => 'alex']])]
    #[TestWith([['inviterName' => 7]])]
    #[TestWith([['inviterEmail' => 7]])]
    public function testAnInvitationThatItCannotReadIsATransportFailure(array $wrong): void
    {
        $api = $this->api(['items' => [$wrong + self::ITEM], 'next' => null, 'previous' => null]);

        $this->expectException(ApiTransportFailed::class);

        $api->invitations(Ulid::fromString(self::TENANT), Invitation::OPEN);
    }

    /**
     * @param array<string, mixed> $answer
     */
    private function api(array $answer): HttpTenantInvitationApi
    {
        return new HttpTenantInvitationApi(new MockHttpClient(function (string $method, string $url, array $options) use ($answer): JsonMockResponse {
            $headers = is_array($options['normalized_headers'] ?? null) ? $options['normalized_headers'] : [];
            $key = is_array($headers['idempotency-key'] ?? null) ? $headers['idempotency-key'][0] ?? '' : '';
            $this->requests[] = [$method, substr($url, strlen(self::BASE_URI)), is_string($key) ? $key : '', is_string($options['body'] ?? null) ? $options['body'] : ''];

            return new JsonMockResponse($answer);
        }, self::BASE_URI));
    }
}
