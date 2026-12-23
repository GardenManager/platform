<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use DateTimeImmutable;
use GardenManager\Web\Access\Application\Query\TenantInvitationApi;
use GardenManager\Web\Access\Application\View\Invitation;
use GardenManager\Web\Access\Application\View\Invitations;
use GardenManager\Web\Access\Application\View\Member;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Calls the invitations of a tenant of identity through its scoped client, which carries the access token of the session
 * and the trace context. An address is only in the body of a request, never in a URL.
 */
final readonly class HttpTenantInvitationApi implements TenantInvitationApi, ResetInterface
{
    private AccessClient $api;

    public function __construct(#[Target('identity.client')] HttpClientInterface $client)
    {
        $this->api = new AccessClient($client);
    }

    public function invitations(Ulid $tenantId, string $state, ?string $cursor = null): Invitations
    {
        $path = self::path($tenantId);
        $page = $this->api->page($path, $cursor, ['state' => $state]);

        return new Invitations(array_map(static fn(array $item): Invitation => self::invitation($path, $item), $page->items), $page->next, $page->previous);
    }

    public function invite(Ulid $tenantId, string $email, string $idempotencyKey): void
    {
        $this->api->changing()->create(self::path($tenantId), $idempotencyKey, ['email' => $email]);
    }

    public function resend(Ulid $tenantId, Ulid $invitationId, string $idempotencyKey): void
    {
        $this->api->changing()->create(self::path($tenantId, $invitationId, 'resend'), $idempotencyKey, []);
    }

    public function revoke(Ulid $tenantId, Ulid $invitationId, string $idempotencyKey): void
    {
        $this->api->changing()->create(self::path($tenantId, $invitationId, 'revoke'), $idempotencyKey, []);
    }

    public function reset(): void
    {
        $this->api->reset();
    }

    private static function path(Ulid $tenantId, ?Ulid $invitationId = null, string $action = ''): string
    {
        return sprintf('v1/tenants/%s/invitations', $tenantId) . (null === $invitationId ? '' : sprintf('/%s/%s', $invitationId, $action));
    }

    /**
     * @param array<array-key, mixed> $item
     */
    private static function invitation(string $path, array $item): Invitation
    {
        [$email, $status, $inviter, $name, $inviterEmail] = [$item['email'] ?? null, $item['status'] ?? null, $item['inviterId'] ?? null, $item['inviterName'] ?? null, $item['inviterEmail'] ?? null];
        [$id, $createdAt, $expiresAt] = [AccessAnswers::id($item['id'] ?? null), self::time($item['createdAt'] ?? null), self::time($item['expiresAt'] ?? null)];
        if (null === $id || null === $createdAt || null === $expiresAt || !is_string($status) || (null !== $email && !is_string($email))) {
            throw AccessClient::unexpected($path, 'an invitation that is not {id, email, status, createdAt, expiresAt}');
        }
        if (!is_string($inviter) || !Uuid::isValid($inviter, Uuid::FORMAT_RFC_4122) || (null !== $name && !is_string($name)) || (null !== $inviterEmail && !is_string($inviterEmail))) {
            throw AccessClient::unexpected($path, 'an invitation that is not {inviterId, inviterName, inviterEmail}');
        }

        return new Invitation($id, $email, $status, new Member(Uuid::fromString($inviter), $name, $inviterEmail), $createdAt, $expiresAt);
    }

    private static function time(mixed $time): ?DateTimeImmutable
    {
        $parsed = is_string($time) ? DateTimeImmutable::createFromFormat(DATE_RFC3339, $time) : false;

        return false === $parsed ? null : $parsed;
    }
}
