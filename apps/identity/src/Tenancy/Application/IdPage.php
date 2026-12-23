<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use Closure;
use Symfony\Component\Uid\Ulid;

/**
 * A page of a list in the order of its ids, ascending or descending as its two readers read it: the next page starts
 * after $nextAfter, the previous one ends before $previousBefore, each null when there is no such page.
 *
 * @template T
 */
final readonly class IdPage
{
    /**
     * @param list<T> $items
     */
    private function __construct(
        public array $items,
        public ?Ulid $nextAfter,
        public ?Ulid $previousBefore,
    ) {}

    /**
     * The first page, the page after $after or the page before $before.
     *
     * @template I
     *
     * @param Closure(?Ulid, int): list<I> $readAfter  the first items after an id, or from the first, in the order of the list
     * @param Closure(Ulid, int): list<I>  $readBefore the last items before an id, in the reverse order
     * @param Closure(I): Ulid             $id
     *
     * @return self<I>
     */
    public static function read(?Ulid $after, ?Ulid $before, int $size, Closure $readAfter, Closure $readBefore, Closure $id): self
    {
        $read = null === $before ? $readAfter($after, $size + 1) : $readBefore($before, $size + 1);
        $items = array_slice($read, 0, $size);
        if (null !== $before) {
            $items = array_reverse($items);
        }
        if ([] === $items) {
            return new self([], null, null);
        }
        $first = $id($items[0]);
        $last = $id($items[count($items) - 1]);
        $more = count($read) > $size;
        $hasNext = null === $before ? $more : [] !== $readAfter($last, 1);
        $hasPrevious = null === $before ? null !== $after && [] !== $readBefore($first, 1) : $more;

        return new self($items, $hasNext ? $last : null, $hasPrevious ? $first : null);
    }
}
