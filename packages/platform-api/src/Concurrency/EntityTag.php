<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Concurrency;

/**
 * The strong entity tag of a version, such as "3" with its quotes. It guards a PATCH and validates no cache: a field
 * that no PATCH changes may differ under the same tag.
 */
final class EntityTag
{
    /**
     * What a text that is no entity tag of a version stands for; no resource has this version.
     */
    public const int NO_VERSION = 0;

    public static function of(int $version): string
    {
        return sprintf('"%d"', $version);
    }

    /**
     * The version of a tag, also of one whose answer the HTTP server compressed: Caddy appends the encoding to it.
     */
    public static function version(string $tag): int
    {
        return 1 === preg_match('/^"([1-9][0-9]{0,17})(?:-(?:gzip|br|zstd))?"$/D', trim($tag), $match) ? (int) $match[1] : self::NO_VERSION;
    }
}
