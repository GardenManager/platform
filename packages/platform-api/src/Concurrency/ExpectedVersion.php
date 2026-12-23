<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Concurrency;

use LogicException;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The version that the If-Match of the current PATCH names. Its processor puts it into the command, whose handler
 * compares it with VersionStale::unlessCurrent().
 */
final readonly class ExpectedVersion
{
    public function __construct(
        private RequestStack $requests,
    ) {}

    /**
     * @return int EntityTag::NO_VERSION, which is stale for every resource, for an If-Match that is no ETag of one
     */
    public function get(): int
    {
        $request = $this->requests->getMainRequest();
        $version = $request?->attributes->get(ConditionalRequests::EXPECTED);
        if (null === $request || !is_int($version)) {
            throw new LogicException('Only a PATCH expects a version.');
        }
        $request->attributes->set(ConditionalRequests::READ, true);

        return $version;
    }
}
