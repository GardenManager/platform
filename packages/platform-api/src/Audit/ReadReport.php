<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Audit;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\AbstractUid;

/**
 * What the answer to a request shows, for the audit log. ReadReportProcessor reports the answers of API Platform; any
 * other controller of a read calls reportFor() before it returns its response, also a streamed one.
 */
final readonly class ReadReport
{
    private const string ATTRIBUTE = '_audit_read_report';

    /**
     * @param list<AbstractUid>    $ids        the id of every resource in the answer
     * @param array<string, mixed> $parameters the query parameters that selected the answer, by name
     * @param AbstractUid|null     $resourceId the one resource of the answer, where no path variable names it
     */
    public function __construct(
        public array $ids,
        public array $parameters = [],
        public ?AbstractUid $resourceId = null,
    ) {}

    public function reportFor(Request $request): void
    {
        $request->attributes->set(self::ATTRIBUTE, $this);
    }

    public static function of(Request $request): ?self
    {
        $report = $request->attributes->get(self::ATTRIBUTE);

        return $report instanceof self ? $report : null;
    }
}
