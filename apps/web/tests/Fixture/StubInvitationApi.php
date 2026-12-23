<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Fixture;

use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The invitations of the tenant StubIdentityApi::TENANT_ID, which StubIdentityApi answers in the kernel tests as
 * identity does, two a page and the newest first: a user without can_manage_members is refused, a repeated key gets the
 * first answer again and sends nothing, and an address has one open invitation and none when a member of the tenant has
 * it. After limit() no email goes out.
 */
final class StubInvitationApi
{
    public const string PENDING = '01JF3Q7X8Y9Z0A1B2C3D4E5J2B';
    public const string EXPIRED = '01JF3Q7X8Y9Z0A1B2C3D4E5J1A';
    private const string ALEX = '9b2f6c3e-5d41-5a7b-8c90-1e2d3f4a5b6c';

    /** @var array<string, array{email: string|null, status: string, inviterName: string|null, expiresAt: string}> by id, the oldest first */
    private static array $invitations = [];

    /** @var list<string> the recipient of every email */
    private static array $emails = [];

    /** @var array<string, array<string, mixed>> the answers by their key */
    private static array $answered = [];

    private static ?int $retryAfter = null;

    /**
     * A pending invitation and an older one that expired.
     */
    public static function start(): void
    {
        self::$invitations = [];
        self::$emails = [];
        self::$answered = [];
        self::$retryAfter = null;
        self::add(self::EXPIRED, 'old@example.com', 'expired', null, '2026-12-01T09:30:00+00:00');
        self::add(self::PENDING, 'jo@example.com', 'pending');
    }

    public static function add(string $id, ?string $email, string $status, ?string $inviterName = 'Alex Gardener', string $expiresAt = '2026-12-30T10:15:00+00:00'): void
    {
        self::$invitations[$id] = ['email' => $email, 'status' => $status, 'inviterName' => $inviterName, 'expiresAt' => $expiresAt];
    }

    /**
     * Closes the invitation as its guest or another user would.
     */
    public static function close(string $id, string $status): void
    {
        self::add($id, null, $status, self::$invitations[$id]['inviterName'] ?? null);
    }

    /**
     * Refuses every email for the seconds.
     */
    public static function limit(int $retryAfter): void
    {
        self::$retryAfter = $retryAfter;
    }

    public static function forgetAll(): void
    {
        self::$invitations = [];
    }

    /**
     * @return list<string>
     */
    public static function emails(): array
    {
        return self::$emails;
    }

    /**
     * @return array<string, string> the statuses by the ids
     */
    public static function statuses(): array
    {
        return array_map(static fn(array $invitation): string => $invitation['status'], self::$invitations);
    }

    /**
     * The answer to a request of the invitations of the tenant, or null for any other request.
     *
     * @param array<array-key, mixed> $query
     * @param array<array-key, mixed> $json
     */
    public static function answer(string $method, string $path, array $query, array $json, bool $permitted, string $key): ?MockResponse
    {
        if (1 !== preg_match(sprintf('#^%sv1/tenants/%s/invitations(?:/([0-9A-Z]{26})/(resend|revoke))?$#D', preg_quote(StubIdentityApi::BASE_URI, '#'), StubIdentityApi::TENANT_ID), $path, $parts)) {
            return null;
        }
        if (!$permitted) {
            return StubGroupApi::problem(403, 'permission-denied');
        }
        if ('GET' === $method) {
            return self::page($query);
        }
        if ('' === $key) {
            return StubGroupApi::problem(400, 'idempotency-key-missing');
        }
        if (isset(self::$answered[$key])) {
            return StubGroupApi::json(self::$answered[$key]);
        }
        [$id, $action] = [$parts[1] ?? null, $parts[2] ?? null];
        $email = is_string($json['email'] ?? null) ? $json['email'] : '';
        $refusal = null === $id ? self::refusal($email) : self::refusalOf($id, 'resend' === $action);
        if (null !== $refusal) {
            return $refusal;
        }
        $id ??= '01JF3Q7X8Y9Z0A1B2C3D4E5K' . sprintf('%02d', count(self::$invitations));
        if ('revoke' === $action) {
            self::close($id, 'revoked');
        } else {
            self::add($id, self::$invitations[$id]['email'] ?? $email, 'pending');
            self::$emails[] = self::$invitations[$id]['email'] ?? '';
        }

        return StubGroupApi::json(self::$answered[$key] = self::item($id));
    }

    private static function refusal(string $email): ?MockResponse
    {
        $open = array_find_key(self::$invitations, static fn(array $invitation): bool => $invitation['email'] === $email);

        return match (true) {
            !str_contains($email, '@') => StubIdentityApi::problem(422, ['type' => 'validation-failed', 'title' => 'Validation failed', 'status' => 422, 'violations' => [['propertyPath' => 'email', 'code' => 'bd79c0ab-ddba-46cc-a703-a7a4b08de310', 'message' => 'This value is not a valid email address.']]]),
            self::isMember($email) => StubGroupApi::problem(409, 'invitee-already-member'),
            null !== $open => StubIdentityApi::problem(409, ['type' => 'invitation-already-open', 'title' => 'Invitation already open', 'status' => 409, 'detail' => 'The detail of the API.', 'invitationId' => $open]),
            default => self::limited(),
        };
    }

    private static function refusalOf(string $id, bool $sends): ?MockResponse
    {
        $invitation = self::$invitations[$id] ?? null;

        return match (true) {
            null === $invitation => StubGroupApi::problem(404, 'invitation-not-found'),
            null === $invitation['email'] => StubGroupApi::problem(409, 'invitation-closed'),
            $sends && self::isMember($invitation['email']) => StubGroupApi::problem(409, 'invitee-already-member'),
            default => $sends ? self::limited() : null,
        };
    }

    private static function limited(): ?MockResponse
    {
        return null === self::$retryAfter ? null : StubIdentityApi::problem(429, ['type' => 'invitation-limit-reached', 'title' => 'Invitation limit reached', 'status' => 429], ['Retry-After' => (string) self::$retryAfter]);
    }

    private static function isMember(string $email): bool
    {
        return in_array($email, array_column(StubGroupApi::people(StubGroupApi::tenantMembers()), 'email'), true);
    }

    /**
     * @param array<array-key, mixed> $query
     */
    private static function page(array $query): MockResponse
    {
        $open = 'open' === ($query['state'] ?? null);
        $listed = array_filter(self::$invitations, static fn(array $invitation): bool => $open === (null !== $invitation['email']));

        return StubGroupApi::page(
            array_map(static fn(string $id): array => [...self::item($id), 'inviterName' => self::$invitations[$id]['inviterName'] ?? null, 'inviterEmail' => 'alex@example.com'], array_reverse(array_keys($listed))),
            is_string($query['cursor'] ?? null) ? $query['cursor'] : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function item(string $id): array
    {
        $invitation = self::$invitations[$id] ?? ['email' => null, 'status' => 'revoked', 'expiresAt' => ''];

        return ['id' => $id, 'tenantId' => StubIdentityApi::TENANT_ID, 'email' => $invitation['email'], 'status' => $invitation['status'], 'inviterId' => self::ALEX, 'createdAt' => '2026-12-23T10:15:00+00:00', 'expiresAt' => $invitation['expiresAt']];
    }
}
