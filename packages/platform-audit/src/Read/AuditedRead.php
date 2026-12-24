<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Read;

use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\ReadReport;
use GardenManager\Platform\Api\Audit\RouteAudit;
use GardenManager\Platform\Audit\AuditEmitter;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\AbstractUid;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * One read of a tenant or of the cell as the audit log records it: the type and the number of the resources in the answer, the ids of
 * the first MAX_IDS of them and what selected them.
 */
final readonly class AuditedRead
{
    public const string TYPE = 'audit.resource.read.v1';
    public const string CELL_TYPE = 'audit.cell-resource.read.v1';
    public const int VERSION = 1;
    public const int MAX_IDS = 100;

    /**
     * The query parameters that choose a page and select nothing.
     */
    private const array PAGING = ['cursor' => true, 'limit' => true];

    /**
     * @param array<string, string> $filter the path variables and the query parameters, masked unless the route shows them
     * @param list<string>          $ids
     */
    private function __construct(
        public ReadTier $tier,
        public string $route,
        public string $resourceType,
        public ?string $resourceId,
        public array $filter,
        public int $count,
        public array $ids,
    ) {}

    /**
     * @param string|null $tenantVariable the path variable of the tenant, which the event carries itself
     */
    public static function of(Request $request, RouteAudit $audit, ReadReport $report, ?string $tenantVariable): self
    {
        if (null === $audit->resource) {
            throw new LogicException('Only a read is recorded as one.');
        }
        /** @var array<string, mixed> $path */
        $path = $request->attributes->get('_route_params', []);
        $resourceId = null === $audit->id ? $report->resourceId : self::uid($path[$audit->id] ?? null);

        $filter = [];
        foreach ($path as $name => $value) {
            if (!str_starts_with($name, '_') && $name !== $audit->id && $name !== $tenantVariable && is_string($value)) {
                $filter[$name] = $value;
            }
        }
        foreach (array_diff_key($report->parameters, self::PAGING) as $name => $value) {
            $filter[$name] = in_array($name, $audit->filters, true) && is_scalar($value)
                ? (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value)
                : AuditEmitter::MASKED;
        }

        return new self(
            AuditClassification::SensitiveRead === $audit->classification ? ReadTier::Sensitive : ReadTier::Standard,
            $request->attributes->getString('_route'),
            $audit->resource,
            $resourceId?->toRfc4122(),
            $filter,
            count($report->ids),
            array_map(static fn(AbstractUid $id): string => $id->toRfc4122(), array_slice($report->ids, 0, self::MAX_IDS)),
        );
    }

    /**
     * @return array<string, mixed> the data of the event
     */
    public function data(): array
    {
        $data = [
            'tier' => $this->tier->value,
            'route' => $this->route,
            'resourceType' => $this->resourceType,
        ];
        if (null !== $this->resourceId) {
            $data['resourceId'] = $this->resourceId;
        }

        return [...$data, 'filter' => (object) $this->filter, 'count' => $this->count, 'ids' => $this->ids];
    }

    private static function uid(mixed $value): AbstractUid
    {
        return match (true) {
            is_string($value) && Ulid::isValid($value, \Symfony\Component\Uid\Ulid::FORMAT_BASE_32) => Ulid::fromString($value),
            is_string($value) && Uuid::isValid($value) => Uuid::fromString($value),
            default => throw new InvalidArgumentException('The resource of a read has a ULID or a UUID.'),
        };
    }
}
