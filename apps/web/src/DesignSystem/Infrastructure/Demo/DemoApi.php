<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Infrastructure\Demo;

use DateTimeImmutable;
use GardenManager\Platform\ApiClient\Problem\ConstraintCode;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A list API in memory for the component demo, as the mock response factory of design_system.demo.client: the plants
 * of a garden page by page, those of one zone with zone=<number>, an empty list of harvests, and the creation and the
 * renaming of a plant, validated as a service API validates, without storing it; the name Busy or Resting is refused
 * with a conflict. The cursors encode an offset; a real API uses keyset cursors. For the error demo,
 * v1/failures/<failure> fails: forbidden, not-found, plant-gone (a registered type), server-error, bad-gateway (no
 * problem), timeout, unreachable, busy and resting (conflicts).
 */
#[When(env: 'dev')]
#[When(env: 'test')]
final class DemoApi
{
    public const string BASE_URI = 'https://demo.invalid/';
    public const int PAGE_SIZE = 5;
    public const string NAME_TAKEN = 'b5d2a0c4-6f5e-4f6b-9a43-1d6f2c8e7a31';
    /** The problem types that DemoProblemTypes registers. */
    public const string BED_RESTING = 'demo-bed-resting';
    public const string PLANT_GONE = 'demo-plant-gone';

    private const array PLANTS = [
        ['Basil', 1, '2026-04-02'], ['Beetroot', 2, '2026-03-18'], ['Borage', 3, '2026-05-01'],
        ['Carrot', 2, '2026-03-11'], ['Chard', 2, '2026-04-20'], ['Chives', 1, '2025-09-14'],
        ['Courgette', 3, '2026-05-12'], ['Cucumber', 3, '2026-05-15'], ['Dill', 1, '2026-04-09'],
        ['Fennel', 2, '2026-04-27'], ['Garlic', 2, '2025-10-30'], ['Kale', 3, '2026-03-25'],
        ['Leek', 2, '2026-04-04'], ['Lettuce', 1, '2026-03-21'], ['Mint', 1, '2025-06-08'],
        ['Onion', 2, '2026-03-14'], ['Parsley', 1, '2026-04-15'], ['Pea', 3, '2026-03-07'],
        ['Pumpkin', 3, '2026-05-20'], ['Radish', 1, '2026-03-28'], ['Rhubarb', 3, '2024-11-02'],
        ['Spinach', 2, '2026-03-03'], ['Tomato', 1, '2026-05-06'],
    ];

    /**
     * @param array<string, mixed> $options
     */
    public function __invoke(string $method, string $url, array $options = []): MockResponse
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        if (1 === preg_match('#^/v1/failures/([a-z-]+)$#', $path, $failure)) {
            return self::failure($failure[1]);
        }

        if ('PATCH' === $method && 1 === preg_match('#^/v1/plants/([^/]+)$#', $path, $plant)) {
            return self::rename(rawurldecode($plant[1]), $options['body'] ?? null);
        }

        return match ($method . ' ' . $path) {
            'GET /v1/plants' => self::json(self::page(self::plants($query['sort'] ?? null, $query['zone'] ?? null), $query['cursor'] ?? null)),
            'GET /v1/harvests' => self::json(['items' => [], 'next' => null, 'previous' => null]),
            'POST /v1/plants' => self::create($options['body'] ?? null),
            default => self::problem(404, ['type' => 'not-found', 'title' => 'Not Found', 'status' => 404]),
        };
    }

    private static function failure(string $failure): MockResponse
    {
        return match ($failure) {
            'forbidden' => self::problem(403, ['type' => 'forbidden', 'title' => 'Forbidden', 'status' => 403]),
            'plant-gone' => self::problem(404, ['type' => self::PLANT_GONE, 'title' => 'Plant gone', 'status' => 404, 'detail' => 'The plant was removed.']),
            'server-error' => self::problem(500, ['type' => 'internal-server-error', 'title' => 'Internal Server Error', 'status' => 500]),
            'bad-gateway' => new MockResponse('<html>Bad Gateway</html>', ['http_code' => 502, 'response_headers' => ['Content-Type' => 'text/html']]),
            // A body that yields an empty chunk is an idle timeout at once.
            'timeout' => new MockResponse((static function (): iterable {
                yield '';
            })()),
            'unreachable' => new MockResponse('', ['error' => 'Could not resolve host: demo.invalid']),
            'busy' => self::conflict('demo-garden-busy'),
            'limited' => self::problem(429, ['type' => 'too-many-requests', 'title' => 'Too Many Requests', 'status' => 429], ['Retry-After' => '30']),
            'resting' => self::conflict(self::BED_RESTING),
            default => self::problem(404, ['type' => 'not-found', 'title' => 'Not Found', 'status' => 404]),
        };
    }

    private static function conflict(string $type): MockResponse
    {
        return self::problem(409, ['type' => $type, 'title' => 'Conflict', 'status' => 409]);
    }

    /**
     * The plants in the order of $sort, only those of the zone $zone names when it is a string.
     *
     * @return list<array{name: string, zone: string, plantedOn: string}>
     */
    private static function plants(mixed $sort, mixed $zone): array
    {
        $plants = array_map(static fn(array $plant): array => ['name' => $plant[0], 'zone' => 'Zone ' . $plant[1], 'plantedOn' => $plant[2]], self::PLANTS);
        if (is_string($zone)) {
            $plants = array_values(array_filter($plants, static fn(array $plant): bool => 'Zone ' . $zone === $plant['zone']));
        }
        $sort = is_string($sort) ? $sort : 'name';
        $descending = str_starts_with($sort, '-');
        $column = ltrim($sort, '-');
        $column = in_array($column, ['name', 'plantedOn'], true) ? $column : 'name';
        usort($plants, static fn(array $a, array $b): int => ($descending ? -1 : 1) * ([$a[$column], $a['name']] <=> [$b[$column], $b['name']]));

        return $plants;
    }

    /**
     * @param list<array{name: string, zone: string, plantedOn: string}> $plants
     *
     * @return array{items: list<array{name: string, zone: string, plantedOn: string}>, next: string|null, previous: string|null}
     */
    private static function page(array $plants, mixed $cursor): array
    {
        $offset = is_string($cursor) && 1 === preg_match('/^o(\d+)$/', (string) base64_decode($cursor, true), $matches) ? (int) $matches[1] : 0;
        $offset = min($offset, count($plants));

        return [
            'items' => array_slice($plants, $offset, self::PAGE_SIZE),
            'next' => $offset + self::PAGE_SIZE < count($plants) ? base64_encode('o' . ($offset + self::PAGE_SIZE)) : null,
            'previous' => $offset > 0 ? base64_encode('o' . max(0, $offset - self::PAGE_SIZE)) : null,
        ];
    }

    private static function create(mixed $body): MockResponse
    {
        $plant = is_string($body) ? json_decode($body, true) : null;
        $plant = is_array($plant) ? $plant : [];
        $name = is_string($plant['name'] ?? null) ? trim($plant['name']) : '';
        $plantedOn = is_string($plant['plantedOn'] ?? null) ? $plant['plantedOn'] : null;
        if (in_array(strtolower($name), ['busy', 'resting'], true)) {
            return self::failure(strtolower($name));
        }
        $violations = self::nameViolations($name, null);
        if (null !== $plantedOn && $plantedOn > new DateTimeImmutable('today')->format('Y-m-d')) {
            $violations[] = self::violation('plantedOn', ConstraintCode::NotLessThanOrEqual, 'This value should be less than or equal to today.');
        }
        if ('3' === ($plant['zone'] ?? null) && true === ($plant['perennial'] ?? null)) {
            $violations[] = ['propertyPath' => 'wateringSchedule', 'code' => null, 'message' => 'Zone 3 has no winter watering for perennial plants.'];
        }
        if ([] !== $violations) {
            return self::problem(422, ['type' => 'validation-failed', 'title' => 'Validation failed', 'status' => 422, 'violations' => $violations]);
        }

        return self::json(['name' => $name, 'zone' => 'Zone ' . (is_string($plant['zone'] ?? null) ? $plant['zone'] : '?'), 'plantedOn' => $plantedOn], 201);
    }

    private static function rename(string $current, mixed $body): MockResponse
    {
        $plant = is_string($body) ? json_decode($body, true) : null;
        $name = is_array($plant) && is_string($plant['name'] ?? null) ? trim($plant['name']) : '';
        if (in_array(strtolower($name), ['busy', 'resting'], true)) {
            return self::failure(strtolower($name));
        }
        $violations = self::nameViolations($name, $current);
        if ([] !== $violations) {
            return self::problem(422, ['type' => 'validation-failed', 'title' => 'Validation failed', 'status' => 422, 'violations' => $violations]);
        }

        return self::json(['name' => $name]);
    }

    /**
     * The violations of the name of a plant: blank, too long, or the name of another known plant than $current.
     *
     * @return list<array{propertyPath: string, code: string, message: string}>
     */
    private static function nameViolations(string $name, ?string $current): array
    {
        if ('' === $name) {
            return [self::violation('name', ConstraintCode::IsBlank, 'This value should not be blank.')];
        }
        if (mb_strlen($name) > 40) {
            return [self::violation('name', ConstraintCode::TooLong, 'This value is too long. It should have 40 characters or less.')];
        }
        $taken = null === $current || 0 !== strcasecmp($current, $name);
        if ($taken && array_any(self::PLANTS, static fn(array $known): bool => 0 === strcasecmp($known[0], $name))) {
            return [['propertyPath' => 'name', 'code' => self::NAME_TAKEN, 'message' => 'A plant with this name already grows in this garden.']];
        }

        return [];
    }

    /**
     * @return array{propertyPath: string, code: string, message: string}
     */
    private static function violation(string $propertyPath, ConstraintCode $code, string $message): array
    {
        return ['propertyPath' => $propertyPath, 'code' => $code->value, 'message' => $message];
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function json(array $body, int $status = 200): MockResponse
    {
        return new MockResponse(json_encode($body, JSON_THROW_ON_ERROR), ['http_code' => $status, 'response_headers' => ['Content-Type' => 'application/json']]);
    }

    /**
     * @param array<string, mixed> $members
     * @param array<string, string> $headers
     */
    private static function problem(int $status, array $members, array $headers = []): MockResponse
    {
        return new MockResponse(json_encode($members, JSON_THROW_ON_ERROR), ['http_code' => $status, 'response_headers' => ['Content-Type' => 'application/problem+json', ...$headers]]);
    }
}
