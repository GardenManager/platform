<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Testing;

use GardenManager\Platform\Api\Concurrency\ConditionalRequests;
use GardenManager\Platform\Api\Http\Problem;
use GardenManager\Platform\Api\Idempotency\IdempotencyKeys;
use GardenManager\Platform\Api\OpenApi\RequestProblems;
use LogicException;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Reads the problems that the exported OpenAPI document of a service declares, for the test of its API.
 */
final readonly class OpenApiProblems
{
    /** The path under which the gates of platform-tenancy answer. */
    private const string TENANT_PATH = '/v1/tenants/{tenantId}';

    private const array TENANT = ['tenant-access-revoked', 'tenant-suspended', 'tenant-not-found', 'tenant-provisioning', 'tenant-deleting', 'service-unavailable'];
    private const array BODY = ['bad-request', 'unsupported-media-type'];
    private const array KEY = ['idempotency-key-missing', 'idempotency-key-invalid', 'idempotency-key-reused', 'idempotency-key-in-progress'];
    private const array VERSION = ['if-match-missing', 'version-stale'];

    /**
     * @param array<array-key, mixed> $document
     */
    public function __construct(
        private array $document,
    ) {}

    public static function export(KernelInterface $kernel): self
    {
        $command = new CommandTester(new Application($kernel)->find('api:openapi:export'));
        if (0 !== $command->execute([])) {
            throw new RuntimeException('The OpenAPI document cannot be exported: ' . $command->getDisplay());
        }
        $document = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);

        return new self(is_array($document) ? $document : throw new RuntimeException('The OpenAPI document is no JSON object.'));
    }

    /**
     * @return array<string, array<string, int>> the status of each problem type by operation, such as `GET /v1/me`
     */
    public function all(): array
    {
        $problems = [];
        foreach ($this->operations() as $name => $operation) {
            $problems[$name] = [];
            foreach (self::member($operation, 'responses') as $status => $response) {
                if ('default' !== $status && (int) $status >= 400) {
                    $problems[$name] += array_fill_keys($this->types($response, $name . ' ' . $status), (int) $status);
                }
            }
        }

        return $problems;
    }

    /**
     * @return list<string> the operations that do not declare the problem, in order
     */
    public function without(string $type): array
    {
        $operations = array_keys(array_filter($this->all(), static fn(array $problems): bool => !isset($problems[$type])));
        sort($operations);

        return $operations;
    }

    /**
     * What each operation lacks of the shared problems that its path, its body, its parameters and its headers show. The
     * document does not show which operation requires a permission or validates its input.
     *
     * @return array<string, string> by operation
     */
    public function violations(): array
    {
        $violations = [];
        $all = $this->all();
        foreach ($this->operations() as $name => $operation) {
            $parameters = array_column(is_array($operation['parameters'] ?? null) ? $operation['parameters'] : [], 'name');
            $path = substr($name, (int) strpos($name, ' ') + 1);
            $keyed = in_array(IdempotencyKeys::HEADER, $parameters, true);
            $missing = array_values(array_diff(array_unique([
                'unauthenticated',
                'not-acceptable',
                ...str_contains($path, '{') ? ['not-found'] : [],
                ...isset($operation['requestBody']) ? self::BODY : [],
                ...in_array(RequestProblems::CURSOR, $parameters, true) ? ['cursor-invalid'] : [],
                ...isset($all[$name]['permission-denied']) ? ['service-unavailable'] : [],
                ...self::TENANT_PATH === $path || str_starts_with($path, self::TENANT_PATH . '/') ? self::TENANT : [],
                ...$keyed ? self::KEY : [],
                ...in_array(ConditionalRequests::HEADER, $parameters, true) ? self::VERSION : [],
            ]), array_keys($all[$name] ?? [])));
            $responses = self::member($operation, 'responses');
            if (!isset($responses['default'])) {
                $missing[] = 'the default response';
            }
            foreach ($responses as $status => $response) {
                if ($keyed && str_starts_with((string) $status, '2') && !isset(self::member(is_array($response) ? $response : [], 'headers')[IdempotencyKeys::REPLAYED_HEADER])) {
                    $missing[] = 'the header ' . IdempotencyKeys::REPLAYED_HEADER;
                }
            }
            if ([] !== $missing) {
                $violations[$name] = 'does not declare ' . implode(', ', $missing) . '.';
            }
        }
        ksort($violations);

        return $violations;
    }

    /**
     * @return array<string, array<array-key, mixed>> by method and path
     */
    private function operations(): array
    {
        $operations = [];
        foreach (self::member($this->document, 'paths') as $path => $item) {
            foreach (is_array($item) ? $item : [] as $method => $operation) {
                if (is_array($operation) && isset($operation['responses'])) {
                    $operations[strtoupper((string) $method) . ' ' . $path] = $operation;
                }
            }
        }

        return $operations;
    }

    /**
     * @return list<string>
     */
    private function types(mixed $response, string $where): array
    {
        $content = self::member($this->resolved($response), 'content');
        if ([Problem::CONTENT_TYPE] !== array_keys($content)) {
            throw new LogicException(sprintf('%s is no %s.', $where, Problem::CONTENT_TYPE));
        }
        $schema = self::member(self::member($content, Problem::CONTENT_TYPE), 'schema');
        $types = [];
        foreach (is_array($schema['oneOf'] ?? null) ? $schema['oneOf'] : [$schema] as $problem) {
            $type = self::member(self::member($this->resolved($problem), 'properties'), 'type')['const'] ?? null;
            $types[] = is_string($type) ? $type : throw new LogicException(sprintf('%s has a problem without a type.', $where));
        }

        return $types;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function resolved(mixed $object): array
    {
        $object = is_array($object) ? $object : [];
        if (!is_string($object['$ref'] ?? null)) {
            return $object;
        }
        $target = $this->document;
        foreach (explode('/', substr($object['$ref'], 2)) as $segment) {
            $target = self::member($target, $segment);
        }

        return $target;
    }

    /**
     * @param array<array-key, mixed> $object
     *
     * @return array<array-key, mixed> empty when there is none
     */
    private static function member(array $object, string $name): array
    {
        return is_array($object[$name] ?? null) ? $object[$name] : [];
    }
}
