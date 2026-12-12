<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Pagination;

/**
 * One page of a list of a service API: its items in order and the opaque cursors of the pages after and before it.
 * A request with a cursor returns the page the cursor names; null means there is no such page.
 */
final readonly class CursorPage
{
    /**
     * @param list<array<string, mixed>> $items the JSON objects of the page
     */
    public function __construct(
        public array $items,
        public ?string $next = null,
        public ?string $previous = null,
    ) {}

    /**
     * The page of a JSON object {items, next, previous}, or null when the object is none: items is not a list of
     * objects, or a cursor is neither a string nor null. An empty cursor is no cursor.
     *
     * @param array<array-key, mixed> $members
     */
    public static function fromMembers(array $members): ?self
    {
        $items = $members['items'] ?? null;
        if (!is_array($items) || !array_is_list($items)) {
            return null;
        }
        $objects = [];
        foreach ($items as $item) {
            if (!is_array($item) || ([] !== $item && array_is_list($item))) {
                return null;
            }
            $object = [];
            foreach ($item as $name => $value) {
                $object[(string) $name] = $value;
            }
            $objects[] = $object;
        }
        $next = $members['next'] ?? null;
        $previous = $members['previous'] ?? null;
        if ((null !== $next && !is_string($next)) || (null !== $previous && !is_string($previous))) {
            return null;
        }

        return new self($objects, '' === $next ? null : $next, '' === $previous ? null : $previous);
    }
}
