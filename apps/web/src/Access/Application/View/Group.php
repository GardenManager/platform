<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Application\View;

use Symfony\Component\Uid\Ulid;

/**
 * A group of a tenant, with the ETag that a change of it names, empty for one of a list.
 */
final readonly class Group
{
    public function __construct(
        public Ulid $id,
        public string $name,
        public string $description,
        public int $memberCount,
        public string $etag = '',
    ) {}
}
