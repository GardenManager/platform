<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Pagination;

use LogicException;

/**
 * The opaque text of the cursor of a list: base64url of the position that the list encodes, without padding.
 */
final class OpaqueCursor
{
    public static function encode(string $position): string
    {
        if ('' === $position) {
            throw new LogicException('A cursor encodes a position; an empty one is no cursor.');
        }

        return rtrim(strtr(base64_encode($position), '+/', '-_'), '=');
    }

    /**
     * @throws InvalidCursor when the cursor is not the text that encode() gives for a position
     */
    public static function decode(string $cursor): string
    {
        $position = 1 === preg_match('/^[A-Za-z0-9_-]+$/D', $cursor) ? base64_decode(strtr($cursor, '-_', '+/'), true) : false;
        if (!is_string($position) || '' === $position || self::encode($position) !== $cursor) {
            throw InvalidCursor::of($cursor);
        }

        return $position;
    }
}
