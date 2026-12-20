<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz;

/**
 * One page of a Read, in no particular order; the continuation token reads the next page and is null on the last.
 */
final readonly class TuplePage
{
    /**
     * @param list<TupleKey> $tuples
     */
    public function __construct(
        public array $tuples,
        public ?string $continuationToken,
    ) {}
}
