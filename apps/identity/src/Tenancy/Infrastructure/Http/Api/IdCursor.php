<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Parameter;
use GardenManager\Platform\Api\Pagination\InvalidCursor;
use GardenManager\Platform\Api\Pagination\OpaqueCursor;
use Symfony\Component\Uid\Ulid;

/**
 * The opaque cursor of a page of a list in the order of its ids, such as the tenants or the roles: base64url of "a" or
 * "b" and the ULID that the page starts after or ends before.
 */
final readonly class IdCursor
{
    private const string AFTER = 'a';
    private const string BEFORE = 'b';

    private function __construct(
        public ?Ulid $after,
        public ?Ulid $before,
    ) {}

    public static function after(Ulid $id): string
    {
        return OpaqueCursor::encode(self::AFTER . $id);
    }

    public static function before(Ulid $id): string
    {
        return OpaqueCursor::encode(self::BEFORE . $id);
    }

    /**
     * The position that the cursor parameter of a list names, or null without one.
     *
     * @throws InvalidCursor when the parameter is repeated or is not one that after() or before() gave
     */
    public static function fromParameter(?Parameter $cursor): ?self
    {
        $value = $cursor?->getValue();

        return match (true) {
            is_string($value) => self::decode($value),
            is_array($value) => throw InvalidCursor::of('[]'),
            default => null,
        };
    }

    /**
     * @throws InvalidCursor when the cursor is not one that after() or before() gave
     */
    public static function decode(string $cursor): self
    {
        $position = OpaqueCursor::decode($cursor);
        $direction = substr($position, 0, 1);
        $id = substr($position, 1);
        $ulid = Ulid::isValid($id, Ulid::FORMAT_BASE_32) ? Ulid::fromBase32($id) : null;
        if (null === $ulid || !in_array($direction, [self::AFTER, self::BEFORE], true) || $direction . $ulid !== $position) {
            throw InvalidCursor::of($cursor);
        }

        return self::AFTER === $direction ? new self($ulid, null) : new self(null, $ulid);
    }
}
