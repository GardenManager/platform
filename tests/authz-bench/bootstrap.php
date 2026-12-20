<?php

declare(strict_types=1);

use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\OpenFgaSettings;
use GardenManager\Platform\Authz\TupleKey;

require '/srv/gm/packages/platform-authz/vendor/autoload.php';

/**
 * The OpenFGA servers of the benchmark and the run that setup.php wrote.
 */
final class Bench
{
    public const array SERVERS = [
        'compose' => 'http://openfga:8080',
        'cache-only' => 'http://bench-openfga-cache-only:8080',
        'uncached' => 'http://bench-openfga-uncached:8080',
    ];
    public const float TIMEOUT = OpenFgaSettings::DEFAULT_TIMEOUT;

    public static function dir(): string
    {
        $dir = getenv('BENCH_DIR');

        return is_string($dir) && '' !== $dir ? $dir : throw new LogicException('BENCH_DIR is not set.');
    }

    /**
     * @return array{store: string, model: string, checks: list<array{string, string, string, bool}>}
     */
    public static function run(): array
    {
        $run = json_decode((string) file_get_contents(self::dir() . '/run.json'), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($run) || !is_string($run['store'] ?? null) || !is_string($run['model'] ?? null) || !is_array($run['checks'] ?? null)) {
            throw new LogicException('run.json is not a run of setup.php.');
        }

        /** @var array{store: string, model: string, checks: list<array{string, string, string, bool}>} $run */
        return $run;
    }

    public static function settings(string $server, string $store, string $model): OpenFgaSettings
    {
        return new OpenFgaSettings(self::SERVERS[$server] ?? throw new InvalidArgumentException('Unknown server ' . $server), $store, $model, self::TIMEOUT);
    }
}

/**
 * A cache of Check answers in the client, in the memory of the worker thread or in Valkey, which the benchmark
 * compares with the caches of OpenFGA; platform-authz has none.
 */
final class ClientCache
{
    /** @var array<string, array{bool, float}> */
    private array $memory = [];

    public function __construct(
        private readonly OpenFgaClient $client,
        private readonly ?Redis $valkey,
        private readonly int $ttl,
    ) {}

    public function check(TupleKey $tuple): bool
    {
        $key = 'authz-bench:' . hash('xxh128', $tuple->toString());
        if (null !== $this->valkey) {
            $cached = $this->valkey->get($key);
            if (is_string($cached)) {
                return '1' === $cached;
            }
            $allowed = $this->client->check($tuple);
            $this->valkey->setex($key, $this->ttl, $allowed ? '1' : '0');

            return $allowed;
        }
        $now = hrtime(true) / 1e9;
        if (isset($this->memory[$key]) && $this->memory[$key][1] > $now) {
            return $this->memory[$key][0];
        }
        $allowed = $this->client->check($tuple);
        $this->memory[$key] = [$allowed, $now + $this->ttl];

        return $allowed;
    }
}
