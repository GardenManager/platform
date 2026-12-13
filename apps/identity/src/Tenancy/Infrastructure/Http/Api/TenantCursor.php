<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use Symfony\Component\Uid\Ulid;

/**
 * The opaque cursor of a page of tenants: base64url of "a" or "b" and the ULID of the tenant the page starts after or
 * ends before.
 */
final readonly class TenantCursor
{
    private const string AFTER = 'a';
    private const string BEFORE = 'b';

    private function __construct(
        public ?Ulid $after,
        public ?Ulid $before,
    ) {}

    public static function after(Ulid $tenantId): string
    {
        return self::encode(self::AFTER . $tenantId);
    }

    public static function before(Ulid $tenantId): string
    {
        return self::encode(self::BEFORE . $tenantId);
    }

    /**
     * @throws InvalidCursor when the cursor is not one that after() or before() gave
     */
    public static function decode(string $cursor): self
    {
        $decoded = 1 === preg_match('/^[A-Za-z0-9_-]+$/', $cursor) ? base64_decode(strtr($cursor, '-_', '+/'), true) : false;
        $direction = is_string($decoded) ? substr($decoded, 0, 1) : '';
        $tenantId = is_string($decoded) ? substr($decoded, 1) : '';
        $ulid = Ulid::isValid($tenantId, Ulid::FORMAT_BASE_32) ? Ulid::fromBase32($tenantId) : null;
        if (null === $ulid || !in_array($direction, [self::AFTER, self::BEFORE], true) || self::encode($direction . $ulid) !== $cursor) {
            throw InvalidCursor::of($cursor);
        }

        return self::AFTER === $direction ? new self($ulid, null) : new self(null, $ulid);
    }

    private static function encode(string $position): string
    {
        return rtrim(strtr(base64_encode($position), '+/', '-_'), '=');
    }
}
