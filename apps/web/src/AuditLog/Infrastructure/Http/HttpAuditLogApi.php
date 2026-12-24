<?php

declare(strict_types=1);

namespace GardenManager\Web\AuditLog\Infrastructure\Http;

use DateTimeImmutable;
use DateTimeZone;
use GardenManager\Platform\ApiClient\ApiClient;
use GardenManager\Platform\ApiClient\Exception\ApiTransportFailed;
use GardenManager\Web\AuditLog\Application\Query\AuditLogApi;
use GardenManager\Web\AuditLog\Application\View\AuditEntries;
use GardenManager\Web\AuditLog\Application\View\AuditEntry;
use GardenManager\Web\AuditLog\Application\View\AuditLogFilter;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Uid\Ulid;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Calls the audit log of audit through its scoped client, which carries the access token of the session and the trace
 * context, PAGE_SIZE entries a page. The page last read is read once per request: the page of web and its table ask
 * for the same page.
 */
final class HttpAuditLogApi implements AuditLogApi, ResetInterface
{
    public const int PAGE_SIZE = 20;
    /** A resource id; Uuid::isValid() refuses most ULIDs in this form for their version and variant bits. */
    private const string RFC_4122 = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    private readonly ApiClient $api;

    /** @var array{string, AuditEntries}|null the query and the answer of the last page read */
    private ?array $last = null;

    public function __construct(#[Target('audit.client')] HttpClientInterface $client)
    {
        $this->api = new ApiClient($client);
    }

    public function entries(Ulid $tenantId, AuditLogFilter $filter, ?string $cursor = null): AuditEntries
    {
        $path = sprintf('v1/tenants/%s/audit-entries', $tenantId);
        $query = [...$filter->query(), 'limit' => (string) self::PAGE_SIZE, ...(null === $cursor || '' === $cursor ? [] : ['cursor' => $cursor])];
        $key = $path . '?' . http_build_query($query);
        if (null !== $this->last && $key === $this->last[0]) {
            return $this->last[1];
        }
        $page = $this->api->page($path, ['query' => $query]);
        $entries = new AuditEntries(array_map(static fn(array $item): AuditEntry => self::entry($path, $item), $page->items), $page->next, $page->previous);
        $this->last = [$key, $entries];

        return $entries;
    }

    public function reset(): void
    {
        $this->last = null;
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function entry(string $path, array $item): AuditEntry
    {
        $id = $item['id'] ?? null;
        $occurredAt = is_string($item['occurredAt'] ?? null) ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $item['occurredAt']) : false;
        $actor = $item['actor'] ?? null;
        $onBehalfOf = $item['onBehalfOf'] ?? null;
        $action = $item['action'] ?? null;
        $resourceType = $item['resourceType'] ?? null;
        $resourceId = $item['resourceId'] ?? null;
        $before = self::values($item['before'] ?? null);
        $after = self::values($item['after'] ?? null);
        $traceId = $item['traceId'] ?? null;
        if (
            !is_string($id) || !Ulid::isValid($id, \Symfony\Component\Uid\Ulid::FORMAT_BASE_32)
            || false === $occurredAt
            || !is_string($actor) || '' === $actor
            || (null !== $onBehalfOf && !is_string($onBehalfOf))
            || !is_string($action) || '' === $action
            || !is_string($resourceType) || '' === $resourceType
            || (null !== $resourceId && (!is_string($resourceId) || 1 !== preg_match(self::RFC_4122, $resourceId)))
            || false === $before || false === $after
            || !is_string($traceId)
        ) {
            throw ApiTransportFailed::unexpectedResponse('GET', $path, 200, 'with an entry that is not {id, occurredAt, actor, onBehalfOf, action, resourceType, resourceId, before, after, traceId}');
        }

        return new AuditEntry(
            Ulid::fromString($id),
            $occurredAt->setTimezone(new DateTimeZone('UTC')),
            $actor,
            $onBehalfOf,
            $action,
            $resourceType,
            null === $resourceId ? null : Ulid::fromString($resourceId),
            $before,
            $after,
            $traceId,
        );
    }

    /**
     * The fields of a JSON object or null, false for anything else.
     *
     * @return array<string, mixed>|false|null
     */
    private static function values(mixed $values): array|false|null
    {
        if (null === $values) {
            return null;
        }
        if (!is_array($values) || ([] !== $values && array_is_list($values))) {
            return false;
        }
        $fields = [];
        foreach ($values as $name => $value) {
            $fields[(string) $name] = $value;
        }

        return $fields;
    }
}
