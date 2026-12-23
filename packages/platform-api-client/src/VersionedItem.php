<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient;

/**
 * A resource as an API answered it, with the ETag that a change of it sends back.
 */
final readonly class VersionedItem
{
    /**
     * @param array<string, mixed> $members the JSON object of the answer
     */
    public function __construct(
        public array $members,
        public string $etag,
    ) {}
}
