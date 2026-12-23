<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Exception;

/**
 * The If-Match of a request names another version of the resource than the current one.
 */
final class VersionStale extends ProblemException
{
    /**
     * Compares the version a command expects with that of the aggregate, whose row the caller has locked: without the
     * lock two commands that expect the same version both pass.
     *
     * @throws self
     */
    public static function unlessCurrent(int $expected, int $current): void
    {
        if ($expected !== $current) {
            throw new self(
                'The resource changed since it was read; read it again and send its ETag as If-Match.',
                ['expected_version' => $expected, 'current_version' => $current],
            );
        }
    }

    public function type(): string
    {
        return 'version-stale';
    }

    public function title(): string
    {
        return 'Version stale';
    }

    public function status(): int
    {
        return 412;
    }
}
