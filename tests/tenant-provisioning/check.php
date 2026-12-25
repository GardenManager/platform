<?php

declare(strict_types=1);

/*
 * What make test-tenant-provisioning looks at, in the container of identity-probe:
 *   check.php state <tenant>     the status of the tenant, and how many memberships, roles and authorization tuples it has
 *   check.php owner <tenant>     the principal ids that own the tenant in OpenFGA
 *   check.php uuid <tenant>      the id of the tenant as PostgreSQL has it
 *   check.php history <tenant>   reads the JSON history of a workflow of the tenant from the standard input, fails when it
 *                                holds anything but ids and the names of the code, and prints the activities in the order
 *                                they were scheduled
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

$tenant = $argv[2] ?? fail('Name a tenant.');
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
        printf("%s %d %d %d\n", false === $status ? 'missing' : $status, $database->fetchOne('SELECT count(*) FROM membership WHERE tenant_id = ?', [$id]), count($roles), $tuples);
        break;

    case 'uuid':
        echo Ulid::fromString($tenant)->toRfc4122(), "\n";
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
                echo substr($name, strlen('tenant-provisioning.')), "\n";
            }
        }
        break;

    default:
        fail('Usage: check.php state|owner|uuid|history <tenant>');
}
