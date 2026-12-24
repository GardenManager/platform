<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Fixture;

use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Uid\Ulid;

/**
 * The audit log API of audit in the kernel tests, as the mock response factory of its scoped client. Like audit it
 * lists the entries of a tenant newest first, by occurredAt and then by id, filtered by the query, limit entries a page,
 * with keyset cursors that a page of the same query gave; it answers a request without a bearer token with a 401, an
 * unknown parameter with a 400 bad-request, an actor that is no principal and a to that is not after from with a 422
 * whose violation names the parameter, and a foreign cursor with a 400 cursor-invalid. answer() replaces the answer of
 * the list of a tenant. It records every request it receives.
 *
 * @phpstan-type Entry array{id: string, occurredAt: string, actor: string, onBehalfOf: string|null, action: string, resourceType: string, resourceId: string|null, before: array<string, mixed>|null, after: array<string, mixed>|null, traceId: string}
 */
final class StubAuditApi
{
    public const string BASE_URI = 'https://api.test/audit/';
    private const array PARAMETERS = ['actor', 'action', 'kind', 'resourceType', 'resourceId', 'from', 'to', 'limit', 'cursor'];

    /** @var array<string, list<Entry>> the items by tenant */
    private static array $entries = [];

    /** @var array<string, MockResponse> by URL without the query */
    private static array $answers = [];

    /** @var list<array{method: string, path: string, query: array<string, string>, headers: array<string, list<string>>}> */
    private static array $requests = [];

    public static function start(): void
    {
        self::$entries = [];
        self::$answers = [];
        self::$requests = [];
    }

    /**
     * The URL of the audit log of $tenant.
     */
    public static function entriesUrl(string $tenant): string
    {
        return self::BASE_URI . 'v1/tenants/' . $tenant . '/audit-entries';
    }

    /**
     * Adds an entry to the log of $tenant; $entry overrides the members of a creation of a tenant by a user.
     *
     * @param array{id?: string, occurredAt?: string, actor?: string, onBehalfOf?: string|null, action?: string, resourceType?: string, resourceId?: string|null, before?: array<string, mixed>|null, after?: array<string, mixed>|null, traceId?: string} $entry
     *
     * @return Entry the item as the API lists it
     */
    public static function add(string $tenant, array $entry = []): array
    {
        $item = [
            'id' => (string) new Ulid(),
            'occurredAt' => '2026-12-16T09:00:00Z',
            'actor' => 'user:cec7633c-828d-5577-8a4a-bbc0cc5aacfe',
            'onBehalfOf' => null,
            'action' => 'create',
            'resourceType' => 'identity.tenant',
            'resourceId' => Ulid::fromString($tenant)->toRfc4122(),
            'before' => null,
            'after' => ['name' => '[masked]', 'status' => 'active'],
            'traceId' => bin2hex(random_bytes(16)),
            ...$entry,
        ];
        self::$entries[$tenant][] = $item;

        return $item;
    }

    /**
     * Answers every later request for the log of $tenant with $response.
     */
    public static function answer(string $tenant, MockResponse $response): void
    {
        self::$answers[self::entriesUrl($tenant)] = $response;
    }

    /**
     * @param array<string, mixed> $members
     */
    public static function problem(int $status, array $members): MockResponse
    {
        return new MockResponse(json_encode($members, JSON_THROW_ON_ERROR), [
            'http_code' => $status,
            'response_headers' => ['Content-Type' => 'application/problem+json'],
        ]);
    }

    /**
     * @return list<array{method: string, path: string, query: array<string, string>, headers: array<string, list<string>>}>
     */
    public static function requests(): array
    {
        return self::$requests;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function __invoke(string $method, string $url, array $options = []): MockResponse
    {
        $headers = [];
        $normalized = $options['normalized_headers'] ?? [];
        foreach (is_array($normalized) ? $normalized : [] as $name => $lines) {
            foreach (is_array($lines) ? $lines : [] as $line) {
                $headers[(string) $name][] = is_string($line) ? (string) preg_replace('/^[^:]+:\s*/', '', $line) : '';
            }
        }
        $path = (string) strtok($url, '?');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $parsed);
        $query = [];
        foreach ($parsed as $name => $value) {
            if (is_string($value)) {
                $query[(string) $name] = $value;
            }
        }
        self::$requests[] = ['method' => $method, 'path' => $path, 'query' => $query, 'headers' => $headers];

        if (!isset($headers['authorization']) || RevokedAccessToken::isRefused($url, $headers['authorization'][0])) {
            return self::problem(401, ['type' => 'unauthenticated', 'title' => 'Unauthenticated', 'status' => 401]);
        }
        if ('GET' !== $method || 1 !== preg_match('#^' . preg_quote(self::BASE_URI, '#') . 'v1/tenants/([0-9A-Z]{26})/audit-entries$#', $path, $tenant)) {
            return self::problem(404, ['type' => 'not-found', 'title' => 'Not Found', 'status' => 404]);
        }

        return self::$answers[$path] ?? self::list($tenant[1], $query);
    }

    /**
     * @param array<string, string> $query
     */
    private static function list(string $tenant, array $query): MockResponse
    {
        $unknown = array_diff(array_keys($query), self::PARAMETERS);
        if ([] !== $unknown) {
            return self::problem(400, ['type' => 'bad-request', 'title' => 'Bad Request', 'status' => 400]);
        }
        if (isset($query['actor']) && 1 !== preg_match('/^(user:[0-9a-f-]{36}|service:[a-z][a-z0-9-]*)$/D', $query['actor'])) {
            return self::invalid('actor', 'This value is not a principal.');
        }
        if (isset($query['from'], $query['to']) && $query['to'] <= $query['from']) {
            return self::invalid('to', 'This value should be after from.');
        }
        $resourceId = $query['resourceId'] ?? null;
        $resourceId = null === $resourceId ? null : (Ulid::isValid($resourceId, \Symfony\Component\Uid\Ulid::FORMAT_BASE_32) ? Ulid::fromString($resourceId)->toRfc4122() : strtolower($resourceId));
        $entries = array_values(array_filter(self::$entries[$tenant] ?? [], static fn(array $entry): bool => (!isset($query['actor']) || $entry['actor'] === $query['actor'])
            && (!isset($query['action']) || $entry['action'] === $query['action'])
            && (!isset($query['kind']) || $query['kind'] === self::kindOf($entry['action']))
            && (!isset($query['resourceType']) || $entry['resourceType'] === $query['resourceType'])
            && (null === $resourceId || $entry['resourceId'] === $resourceId)
            && (!isset($query['from']) || $entry['occurredAt'] >= $query['from'])
            && (!isset($query['to']) || $entry['occurredAt'] < $query['to'])));
        usort($entries, static fn(array $a, array $b): int => [$b['occurredAt'], $b['id']] <=> [$a['occurredAt'], $a['id']]);
        $ids = array_column($entries, 'id');
        $limit = (int) ($query['limit'] ?? 50);
        $cursor = $query['cursor'] ?? null;
        $position = null === $cursor ? false : array_search(substr($cursor, 2), $ids, true);
        if (null !== $cursor && (false === $position || !in_array(substr($cursor, 0, 2), ['a:', 'b:'], true))) {
            return self::problem(400, ['type' => 'cursor-invalid', 'title' => 'Invalid cursor', 'status' => 400]);
        }
        $backwards = null !== $cursor && str_starts_with($cursor, 'b:');
        $start = match (true) {
            false === $position => 0,
            $backwards => max(0, $position - $limit),
            default => $position + 1,
        };
        $end = false !== $position && $backwards ? $position : min(count($entries), $start + $limit);
        $items = array_slice($entries, $start, $end - $start);
        $first = $items[0]['id'] ?? null;
        $last = [] === $items ? null : $items[count($items) - 1]['id'];

        return new MockResponse(json_encode([
            'items' => $items,
            'next' => null !== $last && $end < count($entries) ? 'a:' . $last : null,
            'previous' => null !== $first && $start > 0 ? 'b:' . $first : null,
        ], JSON_THROW_ON_ERROR), ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/json']]);
    }

    private static function kindOf(string $action): string
    {
        return match ($action) {
            'sensitive-read', 'read' => 'read',
            'login', 'logout', 'tenant-switch' => 'authentication',
            default => 'change',
        };
    }

    private static function invalid(string $parameter, string $message): MockResponse
    {
        return self::problem(422, ['type' => 'validation-failed', 'title' => 'Validation failed', 'status' => 422, 'violations' => [
            ['propertyPath' => $parameter, 'code' => null, 'message' => $message],
        ]]);
    }
}
