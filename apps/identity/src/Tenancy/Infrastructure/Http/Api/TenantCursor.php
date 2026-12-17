<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use GardenManager\Platform\Api\Pagination\InvalidCursor;
use GardenManager\Platform\Api\Pagination\OpaqueCursor;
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
        return OpaqueCursor::encode(self::AFTER . $tenantId);
    }

    public static function before(Ulid $tenantId): string
    {
        return OpaqueCursor::encode(self::BEFORE . $tenantId);
    }

    /**
     * @throws InvalidCursor when the cursor is not one that after() or before() gave
     */
    public static function decode(string $cursor): self
    {
        $position = OpaqueCursor::decode($cursor);
        $direction = substr($position, 0, 1);
        $tenantId = substr($position, 1);
        $ulid = Ulid::isValid($tenantId, Ulid::FORMAT_BASE_32) ? Ulid::fromBase32($tenantId) : null;
        if (null === $ulid || !in_array($direction, [self::AFTER, self::BEFORE], true) || $direction . $ulid !== $position) {
            throw InvalidCursor::of($cursor);
        }

        return self::AFTER === $direction ? new self($ulid, null) : new self(null, $ulid);
    }
}
