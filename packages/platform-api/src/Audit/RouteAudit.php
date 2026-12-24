<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Audit;

use Attribute;
use InvalidArgumentException;

/**
 * The audit classification of the routes of a controller class or method. An API Platform operation names it in its
 * extra property "audit", where AuditClassification::Write stands for a RouteAudit of it.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class RouteAudit
{
    /**
     * The extra property of an API Platform operation.
     */
    public const string PROPERTY = 'audit';

    private const string RESOURCE = '/^[a-z][a-z0-9-]*[.][a-z][a-z0-9-]*$/D';

    /**
     * @param string|null  $resource the type of what a read answers, <service>.<resource>
     * @param string|null  $id       the path variable with the id of the one resource a read answers; none for a list
     * @param list<string> $filters  the query parameters whose values the audit log may show; any other one is masked
     * @param string|null  $reason   why the route is not audited
     */
    public function __construct(
        public AuditClassification $classification,
        public ?string $resource = null,
        public ?string $id = null,
        public array $filters = [],
        public ?string $reason = null,
    ) {
        if ($classification->isRead() !== (null !== $resource)) {
            throw new InvalidArgumentException('A read names the type of its resource, and nothing else does.');
        }
        if (null !== $resource && (1 !== preg_match(self::RESOURCE, $resource) || strlen($resource) > 255)) {
            throw new InvalidArgumentException(sprintf('"%s" is no resource type such as identity.tenant.', $resource));
        }
        if (!$classification->isRead() && (null !== $id || [] !== $filters)) {
            throw new InvalidArgumentException('Only a read has the id of a resource or filters.');
        }
        if ((AuditClassification::NotAudited === $classification) !== (null !== $reason && '' !== trim($reason))) {
            throw new InvalidArgumentException('A route that is not audited needs a reason, and no other one has any.');
        }
    }
}
