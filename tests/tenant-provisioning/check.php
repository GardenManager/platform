<?php

declare(strict_types=1);

/*
 * What make test-tenant-provisioning and make test-tenant-lifecycle look at, in the container of identity-probe:
 *   check.php state <tenant>     the status of the tenant, and how many memberships, roles and authorization tuples it has,
 *                                those of its roles and groups included
 *   check.php owner <tenant>     the principal ids that own the tenant in OpenFGA
 *   check.php tables <id>        the tables of identity with a row that names the ULID in either form
 *   check.php uuid <tenant>      the id of the tenant as PostgreSQL has it
 *   check.php ulid <uuid>        the ULID of an id of PostgreSQL
 *   check.php history <tenant>   reads the JSON history of a workflow of the tenant from the standard input, fails when it
 *                                holds anything but ids and the names of the code, and prints the activities in the order
 *                                they were scheduled
 *   check.php trace <tenant> <trace>  one workflow span of the tenant in the trace, each attempt of its activities a span
 *                                below it with its attributes, the writes to OpenFGA below those, and no value of a row in
 *                                any span; prints the outcome of the run, then "<activity> <activity id> <attempt> <ok or
 *                                error>" of each attempt in the order they began
 *   check.php metric <query>     the value of a query of VictoriaMetrics, or none
 */

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Symfony\Component\Uid\Ulid;

require '/srv/gm/apps/identity/vendor/autoload.php';

function fail(string $message): never
{
    fwrite(\STDERR, 'FAIL  ' . $message . "\n");
    exit(1);
}

/**
 * The tuples of an object in OpenFGA, read from its datastore.
 *
 * @return list<array{user: string, relation: string, object: string}>
 */
function tuples(string $object): array
{
    $curl = curl_init(sprintf('%s/stores/%s/read', getenv('OPENFGA_API_URL'), getenv('OPENFGA_STORE_ID')));
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_POSTFIELDS => json_encode(['tuple_key' => ['object' => $object], 'consistency' => 'HIGHER_CONSISTENCY'], JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    ]);
    $answer = curl_exec($curl);
    if (!is_string($answer) || 200 !== curl_getinfo($curl, CURLINFO_RESPONSE_CODE)) {
        fail(sprintf('OpenFGA did not answer the tuples of %s: %s %s', $object, curl_error($curl), (string) $answer));
    }

    return array_column(json_decode($answer, true, flags: JSON_THROW_ON_ERROR)['tuples'], 'key');
}

/**
 * Every payload of a history, decoded, and the message of every failure.
 *
 * @return Generator<string, mixed>
 */
function contents(mixed $node): Generator
{
    if (!is_array($node)) {
        return;
    }
    if (is_string($node['data'] ?? null) && isset($node['metadata'])) {
        yield 'payload' => json_decode((string) base64_decode($node['data'], true), true, flags: JSON_THROW_ON_ERROR);
    }
    foreach ($node as $key => $value) {
        if (in_array($key, ['message', 'stackTrace'], true) && is_string($value)) {
            yield $key => $value;
        }
        yield from contents($value);
    }
}

/**
 * The JSON that a URL answers.
 *
 * @return array<mixed>
 */
function answer(string $url): array
{
    $curl = curl_init($url);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
    $answer = curl_exec($curl);
    if (!is_string($answer) || 200 !== curl_getinfo($curl, CURLINFO_RESPONSE_CODE)) {
        fail(sprintf('%s did not answer: %s %s', $url, curl_error($curl), (string) $answer));
    }

    return json_decode($answer, true, flags: JSON_THROW_ON_ERROR);
}

$tenant = $argv[2] ?? fail('Name a tenant or a query.');
switch ($argv[1] ?? null) {
    case 'state':
        $database = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse((string) getenv('DATABASE_SYSTEM_URL')));
        $id = Ulid::fromString($tenant)->toRfc4122();
        $status = $database->fetchOne('SELECT status FROM tenant WHERE tenant_id = ?', [$id]);
        $roles = $database->fetchFirstColumn('SELECT id FROM role WHERE tenant_id = ?', [$id]);
        $tuples = count(tuples('tenant:' . $tenant));
        foreach ($roles as $role) {
            $tuples += count(tuples(sprintf('role:%s/%s', $tenant, Ulid::fromString($role)->toBase32())));
        }
        foreach ($database->fetchFirstColumn('SELECT id FROM tenant_group WHERE tenant_id = ?', [$id]) as $group) {
            $tuples += count(tuples(sprintf('group:%s/%s', $tenant, Ulid::fromString($group)->toBase32())));
        }
        printf("%s %d %d %d\n", false === $status ? 'missing' : $status, $database->fetchOne('SELECT count(*) FROM membership WHERE tenant_id = ?', [$id]), count($roles), $tuples);
        break;

    case 'tables':
        $database = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse((string) getenv('DATABASE_SYSTEM_URL')));
        foreach ($database->fetchFirstColumn("SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND tablename <> 'doctrine_migration_versions'") as $table) {
            if (0 !== (int) $database->fetchOne(sprintf('SELECT count(*) FROM %s t WHERE to_jsonb(t)::text LIKE ? OR to_jsonb(t)::text LIKE ?', $table), ['%' . $tenant . '%', '%' . Ulid::fromString($tenant)->toRfc4122() . '%'])) {
                echo $table, "\n";
            }
        }
        break;

    case 'uuid':
        echo Ulid::fromString($tenant)->toRfc4122(), "\n";
        break;

    case 'ulid':
        echo Ulid::fromString($tenant)->toBase32(), "\n";
        break;

    case 'owner':
        foreach (tuples('tenant:' . $tenant) as $tuple) {
            if ('owner' === $tuple['relation']) {
                echo $tuple['user'], "\n";
            }
        }
        break;

    case 'history':
        $history = json_decode((string) stream_get_contents(\STDIN), true, flags: JSON_THROW_ON_ERROR);
        foreach (contents($history) as $kind => $content) {
            // The header of the workflow holds the trace.
            if (is_array($content) && ['traceparent'] === array_keys($content)) {
                continue;
            }
            // An enum of a payload, such as the progress of a deletion.
            if ('payload' === $kind && in_array($content, ['more', 'done', 'replaced'], true)) {
                continue;
            }
            if ('payload' === $kind && !is_bool($content) && 1 !== preg_match('/^([0-9A-HJKMNP-TV-Z]{26}|[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12})$/D', is_string($content) ? $content : '')) {
                fail('The history holds more than ids: ' . json_encode($content));
            }
            if (is_string($content) && (str_contains($content, 'Orchard') || str_contains($content, '@') || str_contains($content, 'SQLSTATE') || str_contains($content, 'DETAIL'))) {
                fail(sprintf('The history holds a name or a value of a row in a %s: %s', $kind, $content));
            }
        }
        foreach ($history['events'] ?? [] as $event) {
            $name = $event['activityTaskScheduledEventAttributes']['activityType']['name'] ?? null;
            if (null !== $name) {
                echo substr($name, strpos($name, '.') + 1), "\n";
            }
        }
        break;

    case 'trace':
        $trace = answer('http://victoria-traces:10428/select/jaeger/api/traces/' . ($argv[3] ?? fail('Name a trace.')))['data'][0] ?? fail('VictoriaTraces does not hold the trace.');
        $spans = [];
        foreach ($trace['spans'] as $span) {
            $span['tags'] = array_column($span['tags'], 'value', 'key');
            $span['parent'] = $span['references'][0]['spanID'] ?? '';
            $spans[$span['spanID']] = $span;
        }
        $below = static function (array $span, string $ancestor) use ($spans): bool {
            for ($id = $span['parent']; isset($spans[$id]); $id = $spans[$id]['parent']) {
                if ($id === $ancestor) {
                    return true;
                }
            }

            return false;
        };
        $runs = array_values(array_filter($spans, static fn(array $span): bool => 'workflow tenant-provisioning' === $span['operationName']));
        if (1 !== count($runs)) {
            fail(count($runs) . ' spans of the workflow');
        }
        [$run] = $runs;
        if (!isset($spans[$run['parent']])) {
            fail('The span that asked for the workflow is not in its trace.');
        }
        $activities = array_values(array_filter($spans, static fn(array $span): bool => str_starts_with($span['operationName'], 'run tenant-provisioning.')));
        usort($activities, static fn(array $a, array $b): int => $a['startTime'] <=> $b['startTime']);
        foreach ([$run, ...$activities] as $span) {
            $tags = $span['tags'];
            if ($tenant !== ($tags['tenant_id'] ?? null) || 'tenant-provisioning' !== ($tags['temporal.workflow.type'] ?? null)
                || !str_starts_with($tags['temporal.workflow.id'] ?? '', 'tenant-provisioning/' . $tenant) || $run['tags']['temporal.workflow.run_id'] !== ($tags['temporal.workflow.run_id'] ?? null)) {
                fail(sprintf('The span "%s" has the attributes %s.', $span['operationName'], json_encode($tags)));
            }
        }
        echo $run['tags']['outcome'], "\n";
        foreach ($activities as $span) {
            if ($run['spanID'] !== $span['parent']) {
                fail(sprintf('The span "%s" is no child of that of the workflow.', $span['operationName']));
            }
            $failed = 'true' === ($span['tags']['error'] ?? null);
            $writes = array_filter($spans, static fn(array $call): bool => str_ends_with((string) ($call['tags']['url.full'] ?? ''), '/write') && $below($call, $span['spanID']));
            if ('run tenant-provisioning.grant-access' === $span['operationName'] && [] === $writes) {
                fail('An attempt of grant-access has no write to OpenFGA below it.');
            }
            printf("%s %s %d %s\n", substr($span['operationName'], strlen('run tenant-provisioning.')), $span['tags']['temporal.activity.id'], $span['tags']['temporal.activity.attempt'], $failed ? 'error' : 'ok');
        }
        $json = json_encode($trace, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        foreach (['Orchard', 'example.com', 'SQLSTATE', 'DETAIL', 'exception.message', 'exception.stacktrace'] as $text) {
            if (str_contains($json, $text)) {
                fail(sprintf('The trace holds "%s": %s', $text, substr($json, max(0, strpos($json, $text) - 300), 500)));
            }
        }
        break;

    case 'metric':
        $result = answer('http://victoria-metrics:8428/api/v1/query?' . http_build_query(['query' => $tenant]))['data']['result'];
        echo $result[0]['value'][1] ?? 'none', "\n";
        break;

    default:
        fail('Usage: check.php state|owner|tables|uuid|ulid|history|trace|metric <tenant or query>');
}
