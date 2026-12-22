<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Parameter;
use GardenManager\Platform\Api\Pagination\InvalidCursor;
use GardenManager\Platform\Api\Pagination\OpaqueCursor;
use Symfony\Component\Uid\Ulid;

/**
 * The opaque cursor of a page of a list in the order of its ids: base64url of the name of the list, such as "roles", a
 * colon, "a" or "b" and the ULID that the page starts after or ends before. So no list takes a cursor of another.
 */
final readonly class IdCursor
{
    private const string AFTER = 'a';
    private const string BEFORE = 'b';

    private function __construct(
        public ?Ulid $after,
        public ?Ulid $before,
    ) {}

    public static function after(string $list, Ulid $id): string
    {
        return self::encode($list, self::AFTER, $id);
    }

    public static function before(string $list, Ulid $id): string
    {
        return self::encode($list, self::BEFORE, $id);
    }

    /**
     * The position that the cursor parameter of the list names, or null without one.
     *
     * @throws InvalidCursor when the parameter is repeated or is not one that after() or before() gave for the list
     */
    public static function fromParameter(string $list, ?Parameter $cursor): ?self
    {
        $value = $cursor?->getValue();

        return match (true) {
            is_string($value) => self::decode($list, $value),
            is_array($value) => throw InvalidCursor::of('[]'),
            default => null,
        };
    }

    /**
     * @throws InvalidCursor when the cursor is not one that after() or before() gave for the list
     */
    public static function decode(string $list, string $cursor): self
    {
        $position = substr(OpaqueCursor::decode($cursor), strlen($list) + 1);
        $direction = substr($position, 0, 1);
        $id = substr($position, 1);
        $ulid = Ulid::isValid($id, Ulid::FORMAT_BASE_32) ? Ulid::fromBase32($id) : null;
        if (null === $ulid || !in_array($direction, [self::AFTER, self::BEFORE], true) || self::encode($list, $direction, $ulid) !== $cursor) {
            throw InvalidCursor::of($cursor);
        }

        return self::AFTER === $direction ? new self($ulid, null) : new self(null, $ulid);
    }

    private static function encode(string $list, string $direction, Ulid $id): string
    {
        return OpaqueCursor::encode(sprintf('%s:%s%s', $list, $direction, $id));
    }
}
