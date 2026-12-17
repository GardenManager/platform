<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Http\Api;

use DateTimeImmutable;
use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryPosition;
use GardenManager\Platform\Api\Pagination\InvalidCursor;
use GardenManager\Platform\Api\Pagination\OpaqueCursor;
use Symfony\Component\Uid\Ulid;

/**
 * The opaque cursor of a page of an audit log: base64url of "a" or "b", the Unix time of the change, from 1970 to 9999,
 * and the ULID of the entry the page starts after or ends before.
 */
final readonly class AuditEntryCursor
{
    private const string AFTER = 'a';
    private const string BEFORE = 'b';
    private const string POSITION = '/^([ab])([0-9]{1,12})[.]([0-7][0-9A-HJKMNP-TV-Z]{25})$/D';
    // 9999-12-31T23:59:59Z
    private const int LAST_SECOND = 253402300799;

    private function __construct(
        public ?AuditEntryPosition $after,
        public ?AuditEntryPosition $before,
    ) {}

    public static function after(AuditEntryPosition $position): string
    {
        return OpaqueCursor::encode(self::text(self::AFTER, $position));
    }

    public static function before(AuditEntryPosition $position): string
    {
        return OpaqueCursor::encode(self::text(self::BEFORE, $position));
    }

    /**
     * @throws InvalidCursor when the cursor is not one that after() or before() gave
     */
    public static function decode(string $cursor): self
    {
        $text = OpaqueCursor::decode($cursor);
        if (1 !== preg_match(self::POSITION, $text, $match) || (int) $match[2] > self::LAST_SECOND) {
            throw InvalidCursor::of($cursor);
        }
        $occurredAt = DateTimeImmutable::createFromFormat('U', $match[2]);
        if (false === $occurredAt) {
            throw InvalidCursor::of($cursor);
        }
        $position = new AuditEntryPosition($occurredAt, Ulid::fromBase32($match[3]));
        if (self::text($match[1], $position) !== $text) {
            throw InvalidCursor::of($cursor);
        }

        return self::AFTER === $match[1] ? new self($position, null) : new self(null, $position);
    }

    private static function text(string $direction, AuditEntryPosition $position): string
    {
        return $direction . $position->occurredAt->getTimestamp() . '.' . $position->id->toBase32();
    }
}
