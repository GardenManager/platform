<?php

declare(strict_types=1);

// The client of tests/identity-events/check.sh, in the identity-events-check container: php check.php <action> [arguments]
//   setup                  creates the inbox and consumer_sample of the fixture consumer in platform_test, empty
//   drained <seconds>      waits until the outbox of identity is empty
//   create                 signs alice in at authentik, creates an organization and a tenant of it through the API and
//                          waits until its workflow activated the tenant,
//                          each request in a trace of its own, remembering the name of the organization before its
//                          POST and each id once it has it, and remembers the run and its five events
//   pending                prints the number of unpublished and of marked outbox rows of the run
//   topic <copies>         checks the records of the run on identity.events.v1: once or twice each, valid, keyed by
//                          their aggregate, with tenant, actor, version and the traceparent of their request, and
//                          remembers the offsets of the copies
//   effects <seconds>      waits until the group of the consumer committed past every copy of the run, then checks
//                          one row of each event in consumer_sample and the inbox and none on identity.events.v1.dlq
//   events                 prints the ids of the events of the run, one per line
//   trace                  checks each consumer span of each event of the run in VictoriaTraces: a child of the
//                          server span of identity, or below the span of the activity of its workflow, that wrote the
//                          event
//   invite <seconds>       alice invites a new address to the tenant of the run through the API, waits for the email in
//                          Mailpit and checks its link: identity stored the hash of its token only, and the token is
//                          neither in the answer nor in the command on notification.send-email.v1; writes the token to
//                          the file token of the state for check.sh to search the logs for
//   reads <seconds>        alice reads the tenant of the run and its members through the API, each request in a trace of its
//                          own, and waits until audit.events.v1 holds one valid event of each: the first is a standard
//                          read, which identity sent itself and alice repeats until one arrives, the second a sensitive
//                          one of its outbox
//   dropped <reads>        with the broker stopped, alice reads the tenant that many times: every answer comes within the
//                          flush timeout, and VictoriaMetrics counts that many more dropped reads
//   remove                 deletes the organization of the run from identity with its admins, its tenants and their
//                          memberships, roles and invitations, also when create stopped after the organization or got no answer to
//                          its POST, and the tuples they grant, from the store of the OPENFGA_* settings, before the
//                          deletion commits
// with the variables of tests/identity-events/compose.yaml set. tests/identity-events/check.sh runs it.

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use GardenManager\Platform\Messaging\Testing\EventContract;
use GardenManager\Platform\Messaging\Tests\Fixture\InboxTables;
use GardenManager\Platform\Messaging\Tests\Fixture\OutboxTable;
use RdKafka\Conf;
use RdKafka\KafkaConsumer;
use RdKafka\TopicPartition;
use Symfony\Component\Uid\Ulid;

require '/srv/gm/packages/platform-messaging/vendor/autoload.php';
require '/docker/authentik/api.php';
require '/tests/login/web.php';

const TOPIC = 'identity.events.v1';
const DEAD_LETTERS = TOPIC . '.dlq';
const EMAILS = 'notification.send-email.v1';
const AUDIT = 'audit.events.v1';
const READ = 'audit.resource.read.v1';
// The flush timeout of platform_messaging.best_effort with what a loaded machine adds to a request, in milliseconds.
const ANSWER_WITHIN = 1000;
const PARTITIONS = 3;
const CONTRACTS = '/srv/gm/contracts/events';
const CLIENT = 'web';
const REDIRECT_URI = 'https://app.gm.localtest.me/oidc/callback';
const ORGANIZATION = 'identity.organization.created.v1';
/** The span of the activity that writes the events of a new tenant. */
const ACTIVATION = 'run tenant-provisioning.activate';
const TENANT = 'identity.tenant.created.v1';
const MEMBERSHIP = 'identity.membership.created.v1';
const ROLE = 'identity.role.created.v1';
const ADMINISTRATOR = ['can_manage_members', 'can_manage_groups', 'can_manage_roles', 'can_view_audit_log'];
const AUDITOR = ['can_view_audit_log'];

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

/**
 * @param string|Closure(): string $failure the message, or what builds it once the time is up
 */
function wait_until(int $seconds, callable $condition, string|Closure $failure): void
{
    $deadline = microtime(true) + $seconds;
    while (!$condition()) {
        if (microtime(true) > $deadline) {
            fail(is_string($failure) ? $failure : $failure());
        }
        usleep(250_000);
    }
}

function base64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/**
 * Signs alice in and runs the authorization code flow with PKCE of web, without web.
 */
function accessToken(): string
{
    $base = env('AUTHENTIK_URL');
    $browser = new Client($base);
    signIn($browser, 'alice', env('DEV_USER_PASSWORD'));
    $verifier = base64url(random_bytes(32));
    $state = base64url(random_bytes(16));
    $response = $browser->request('GET', '/application/o/authorize/?' . http_build_query([
        'client_id' => CLIENT,
        'response_type' => 'code',
        'redirect_uri' => REDIRECT_URI,
        'scope' => 'openid email profile',
        'state' => $state,
        'code_challenge' => base64url(hash('sha256', $verifier, true)),
        'code_challenge_method' => 'S256',
    ]), follow: false);
    $callback = query($response['location'] ?? '');
    expect(($callback['state'] ?? null) === $state && isset($callback['code']), sprintf('the authorization of alice answered %d to %s', $response['status'], $response['location'] ?? 'nowhere'));
    $tokens = new Client($base)->form('/application/o/token/', [
        'grant_type' => 'authorization_code',
        'code' => $callback['code'],
        'redirect_uri' => REDIRECT_URI,
        'code_verifier' => $verifier,
    ], ['Authorization: Basic ' . base64_encode(CLIENT . ':' . env('WEB_OIDC_CLIENT_SECRET'))]);

    return text($tokens, 'access_token');
}

/**
 * A POST to identity through Traefik with a JSON body, in the trace of $traceparent; answers the JSON object.
 *
 * @param array<string, mixed>|null $json
 *
 * @return array<mixed>
 */
function post(string $path, string $accessToken, string $traceparent, ?array $json = null): array
{
    $curl = curl_init(env('API_URL') . '/identity' . $path);
    expect($curl !== false, 'curl_init() failed');
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => null === $json ? '' : json_encode($json, JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'Authorization: Bearer ' . $accessToken, 'traceparent: ' . $traceparent, 'Idempotency-Key: ' . bin2hex(random_bytes(16))],
    ]);
    $answer = curl_exec($curl);
    expect(is_string($answer), sprintf('POST %s failed: %s', $path, curl_error($curl)));
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $body = json_decode($answer, true);
    expect($status >= 200 && $status < 300 && is_array($body), sprintf('POST %s answered %d: %s', $path, $status, substr($answer, 0, 300)));

    return $body;
}

/**
 * A GET of the tenant of the run through Traefik, in the trace of $traceparent; answers the milliseconds it took.
 */
function read(string $path, string $accessToken, string $traceparent): float
{
    $curl = curl_init(env('API_URL') . '/identity/v1/tenants/' . $path);
    expect($curl !== false, 'curl_init() failed');
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $accessToken, 'traceparent: ' . $traceparent],
    ]);
    $started = hrtime(true);
    $answer = curl_exec($curl);
    $took = (hrtime(true) - $started) / 1_000_000;
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    expect(200 === $status, sprintf('GET %s answered %d: %s', $path, $status, substr((string) $answer, 0, 300)));

    return $took;
}

/**
 * The standard reads of identity that VictoriaMetrics counts as dropped in the last hour.
 */
function droppedReads(): float
{
    // Without latency_offset an instant query hides the samples of the last 30 s and answers older ones.
    $answer = file_get_contents(env('METRICS_URL') . '/api/v1/query?' . http_build_query([
        'query' => 'sum(increase_pure((last_over_time({__name__="audit.standard_reads",outcome="dropped"}[95m]) default 0)[1h:15s]))',
        'latency_offset' => '1ms',
    ]));
    $body = is_string($answer) ? json_decode($answer, true) : null;

    return is_array($body) ? (float) ($body['data']['result'][0]['value'][1] ?? 0) : 0.0;
}

/**
 * A traceparent of a new trace, sampled.
 */
function traceparent(): string
{
    return sprintf('00-%s-%s-01', bin2hex(random_bytes(16)), bin2hex(random_bytes(8)));
}

function connect(string $variable): Connection
{
    return DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse(env($variable)));
}

/**
 * @return array{organization: string, tenant: string, membership: string, principal: string, traces: array<string, string>, events: array<string, array{type: string, aggregate: string}>, offsets?: array<int, int>}
 */
function run(): array
{
    $file = env('STATE_DIR') . '/run.json';
    $run = is_file($file) ? json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : null;

    return is_array($run) && isset($run['events']) ? $run : fail('No run was created.');
}

/**
 * The organization of a name, or null when no organization has it.
 */
function organizationNamed(Connection $identity, string $name): ?Ulid
{
    $ids = $identity->createQueryBuilder()->select('id')->from('organization')->where('name = :name')->setParameter('name', $name)->executeQuery()->fetchFirstColumn();
    expect(count($ids) <= 1, sprintf('%d organizations are named %s.', count($ids), $name));

    return [] === $ids ? null : Ulid::fromString((string) $ids[0]);
}

/**
 * The tuples that identity writes for the rows of an organization: of its admins, and of each of its tenants that of
 * the organization and those of its memberships and of its default roles.
 *
 * @param list<string> $tenants the tenant ids in RFC 4122 form
 *
 * @return list<array{user: string, relation: string, object: string}>
 */
function granted(Connection $identity, Ulid $organization, array $tenants): array
{
    $tuples = [];
    $admins = $identity->createQueryBuilder()->select('user_id')->from('organization_admin')->where('organization_id = :organization')->setParameter('organization', $organization->toRfc4122())->executeQuery()->fetchFirstColumn();
    foreach ($admins as $user) {
        $tuples[] = ['user' => 'user:' . $user, 'relation' => 'admin', 'object' => 'organization:' . $organization];
    }
    foreach ($tenants as $tenant) {
        $object = 'tenant:' . Ulid::fromString($tenant);
        $tuples[] = ['user' => 'organization:' . $organization, 'relation' => 'organization', 'object' => $object];
        $memberships = $identity->createQueryBuilder()->select('user_id', 'role')->from('membership')->where('tenant_id = :tenant')->setParameter('tenant', $tenant)->executeQuery()->fetchAllAssociative();
        foreach ($memberships as $membership) {
            $relation = match ($membership['role']) {
                'owner' => 'owner',
                default => fail(sprintf('The tenant %s has a membership of the unknown role %s.', $object, var_export($membership['role'], true))),
            };
            $tuples[] = ['user' => 'user:' . $membership['user_id'], 'relation' => $relation, 'object' => $object];
        }
        $roles = $identity->createQueryBuilder()->select('id', 'default_role')->from('role')->where('tenant_id = :tenant')->setParameter('tenant', $tenant)->executeQuery()->fetchAllAssociative();
        foreach ($roles as $row) {
            $role = sprintf('role:%s/%s', Ulid::fromString($tenant), Ulid::fromString((string) $row['id']));
            $tuples[] = ['user' => $object, 'relation' => 'tenant', 'object' => $role];
            $permissions = match ($row['default_role']) {
                'administrator' => ADMINISTRATOR,
                'auditor' => AUDITOR,
                default => fail(sprintf('The tenant %s has the unknown role %s.', $object, var_export($row['default_role'], true))),
            };
            foreach ($permissions as $permission) {
                $tuples[] = ['user' => $role . '#assignee', 'relation' => $permission, 'object' => $object];
            }
        }
    }

    return $tuples;
}

/**
 * The settings of make fga-apply that identity reads.
 *
 * @return array{url: string, store: string, model: string}
 */
function openFgaSettings(): array
{
    return ['url' => env('OPENFGA_API_URL'), 'store' => env('OPENFGA_STORE_ID'), 'model' => env('OPENFGA_MODEL_ID')];
}

/**
 * Deletes tuples in one Write of OpenFGA; a missing tuple is no error.
 *
 * @param array{url: string, store: string, model: string}            $settings
 * @param list<array{user: string, relation: string, object: string}> $tuples
 */
function deleteTuples(array $settings, array $tuples): void
{
    if ([] === $tuples) {
        return;
    }
    expect(count($tuples) <= 100, sprintf('%d tuples do not fit in one Write of OpenFGA.', count($tuples)));
    $curl = curl_init(sprintf('%s/stores/%s/write', rtrim($settings['url'], '/'), $settings['store']));
    expect($curl !== false, 'curl_init() failed');
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['authorization_model_id' => $settings['model'], 'deletes' => ['tuple_keys' => $tuples, 'on_missing' => 'ignore']], JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    ]);
    $answer = curl_exec($curl);
    expect(is_string($answer), sprintf('The Write of OpenFGA failed: %s', curl_error($curl)));
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    expect(200 === $status, sprintf('The Write of OpenFGA answered %d: %s', $status, substr($answer, 0, 300)));
}

/**
 * @return array<string, mixed> the outbox rows of the run by event id
 */
function outbox(Connection $identity, array $aggregates): array
{
    $rows = $identity->createQueryBuilder()
        ->select('id', 'type', 'aggregateid', 'published_at')
        ->from('outbox')
        ->where('aggregateid IN (:aggregates)')
        ->setParameter('aggregates', $aggregates, Doctrine\DBAL\ArrayParameterType::STRING)
        ->executeQuery()
        ->fetchAllAssociative();

    return array_column($rows, null, 'id');
}

/**
 * @param array<string, mixed> $run
 */
function remember(array $run): void
{
    file_put_contents(env('STATE_DIR') . '/run.json', json_encode($run, JSON_THROW_ON_ERROR));
}

/**
 * The id of the event a record carries, in RFC 4122 form, or '' for a record that is no event.
 *
 * @param array<string, mixed> $event
 */
function event_id(array $event): string
{
    return isset($event['id']) && is_string($event['id']) && Ulid::isValid($event['id']) ? Ulid::fromString($event['id'])->toRfc4122() : '';
}

/**
 * Every record of a topic, in the order of each partition.
 *
 * @return list<array{partition: int, offset: int, key: ?string, headers: array<string, string>, event: array<string, mixed>, payload: string}>
 */
function records(string $topic = TOPIC): array
{
    $conf = new Conf();
    $conf->set('bootstrap.servers', env('KAFKA_BROKERS'));
    $conf->set('group.id', 'identity-events-check-' . bin2hex(random_bytes(6)));
    $conf->set('enable.auto.commit', 'false');
    $conf->set('enable.partition.eof', 'true');
    $consumer = new KafkaConsumer($conf);
    $partitions = [];
    for ($partition = 0; $partition < PARTITIONS; ++$partition) {
        $partitions[] = new TopicPartition($topic, $partition, RD_KAFKA_OFFSET_BEGINNING);
    }
    $consumer->assign($partitions);
    $records = [];
    $ended = [];
    $deadline = microtime(true) + 60;
    while (count($ended) < PARTITIONS) {
        if (microtime(true) > $deadline) {
            fail('Reading the topic took longer than 60 s.');
        }
        $message = $consumer->consume(1000);
        if (RD_KAFKA_RESP_ERR__PARTITION_EOF === $message->err) {
            $ended[$message->partition] = true;
        } elseif (RD_KAFKA_RESP_ERR_NO_ERROR === $message->err) {
            unset($ended[$message->partition]);
            $event = json_decode((string) $message->payload, true, flags: JSON_THROW_ON_ERROR);
            $records[] = ['partition' => $message->partition, 'offset' => $message->offset, 'key' => $message->key, 'headers' => $message->headers ?? [], 'event' => is_array($event) ? $event : [], 'payload' => (string) $message->payload];
        } elseif (RD_KAFKA_RESP_ERR__TIMED_OUT !== $message->err) {
            fail('Reading the topic failed: ' . $message->errstr());
        }
    }
    // Returning releases the consumer, which closes and destroys it; KafkaConsumer::close() would leave its threads running.
    return $records;
}

/**
 * The rows of a table of the fixture consumer for the events of the run, as platform_system reads them.
 *
 * @param list<string> $ids event ids in RFC 4122 form
 *
 * @return list<array<string, mixed>>
 */
function handled(string $table, array $ids): array
{
    $system = OutboxTable::system();
    try {
        $query = $system->createQueryBuilder()->select('*')->from($table)->where('id IN (:ids)')->setParameter('ids', $ids, Doctrine\DBAL\ArrayParameterType::STRING);

        return $query->executeQuery()->fetchAllAssociative();
    } finally {
        $system->close();
    }
}

$action = $argv[1] ?? fail('Usage: check.php <action> [arguments]');
switch ($action) {
    case 'setup':
        InboxTables::create();
        @unlink(env('STATE_DIR') . '/run.json');
        echo "The inbox and consumer_sample of platform_test are empty.\n";
        break;

    case 'drained':
        $seconds = (int) ($argv[2] ?? 60);
        $identity = connect('IDENTITY_SYSTEM_DATABASE_URL');
        wait_until($seconds, static fn(): bool => 0 === (int) $identity->createQueryBuilder()->select('count(*)')->from('outbox')->executeQuery()->fetchOne(), "The outbox of identity still has rows after $seconds s.");
        echo "The outbox of identity is empty.\n";
        break;

    case 'create':
        $token = accessToken();
        $principal = uuid5(env('CELL_NAMESPACE'), text(claims($token), 'sub'));
        post('/v1/me/session', $token, traceparent());
        $traces = ['organization' => traceparent(), 'tenant' => traceparent()];
        $suffix = bin2hex(random_bytes(4));
        $name = 'Identity events check ' . $suffix;
        remember(['name' => $name]);
        $organization = text(post('/v1/organizations', $token, $traces['organization'], ['name' => $name]), 'id');
        remember(['organization' => $organization]);
        $tenant = text(post(sprintf('/v1/organizations/%s/tenants', $organization), $token, $traces['tenant'], ['name' => 'Kill test ' . $suffix]), 'id');
        remember(['organization' => $organization, 'tenant' => $tenant]);
        $identity = connect('IDENTITY_SYSTEM_DATABASE_URL');
        $status = static fn(): mixed => $identity->createQueryBuilder()->select('status')->from('tenant')->where('tenant_id = :tenant')->setParameter('tenant', Ulid::fromString($tenant)->toRfc4122())->executeQuery()->fetchOne();
        wait_until(60, static fn(): bool => 'active' === $status(), static fn(): string => sprintf('The tenant %s is %s after 60 s.', $tenant, var_export($status(), true)));
        $memberships = $identity->createQueryBuilder()->select('id')->from('membership')->where('tenant_id = :tenant')->setParameter('tenant', Ulid::fromString($tenant)->toRfc4122())->executeQuery()->fetchFirstColumn();
        expect(1 === count($memberships), sprintf('The tenant %s has %d memberships.', $tenant, count($memberships)));
        $membership = (string) $memberships[0];
        $roles = $identity->createQueryBuilder()->select('id')->from('role')->where('tenant_id = :tenant')->setParameter('tenant', Ulid::fromString($tenant)->toRfc4122())->executeQuery()->fetchFirstColumn();
        $aggregates = [Ulid::fromString($organization)->toRfc4122(), Ulid::fromString($tenant)->toRfc4122(), $membership, ...array_map(strval(...), $roles)];
        $events = [];
        foreach (outbox($identity, $aggregates) as $id => $row) {
            $events[(string) $id] = ['type' => (string) $row['type'], 'aggregate' => (string) $row['aggregateid']];
        }
        $types = array_column($events, 'type');
        sort($types);
        expect([MEMBERSHIP, ORGANIZATION, ROLE, ROLE, TENANT] === $types, 'The outbox of identity does not hold the five events of the run: ' . json_encode($types));
        remember([
            'organization' => $organization,
            'tenant' => $tenant,
            'membership' => $membership,
            'principal' => $principal,
            'traces' => $traces,
            'events' => $events,
        ]);
        printf("alice created the organization %s and the tenant %s; the outbox holds their five events.\n", $organization, $tenant);
        break;

    case 'pending':
        $run = run();
        $rows = outbox(connect('IDENTITY_SYSTEM_DATABASE_URL'), array_values(array_unique(array_column($run['events'], 'aggregate'))));
        $unpublished = count(array_filter($rows, static fn(array $row): bool => null === $row['published_at']));
        printf("%d %d\n", $unpublished, count($rows) - $unpublished);
        break;

    case 'topic':
        $copies = $argv[2] ?? 'once';
        $run = run();
        $tenant = $run['tenant'];
        $seen = [];
        $offsets = [];
        foreach (records() as $record) {
            $event = $record['event'];
            $id = event_id($event);
            if (!isset($run['events'][$id])) {
                continue;
            }
            $offsets[$record['partition']] = max($offsets[$record['partition']] ?? 0, $record['offset'] + 1);
            $expected = $run['events'][$id];
            $type = $expected['type'];
            try {
                new EventContract(CONTRACTS, $type)->assertProduced(json_decode((string) json_encode($event), flags: JSON_THROW_ON_ERROR));
            } catch (InvalidArgumentException $exception) {
                fail(sprintf('The record of %s breaks the contract of %s: %s', $id, $type, $exception->getMessage()));
            }
            if ($record['key'] !== $expected['aggregate'] || ($event['subject'] ?? null) !== $expected['aggregate'] || ($event['type'] ?? null) !== $type) {
                fail("The record of $id is not the event of its aggregate, keyed by it.");
            }
            $traceparent = ORGANIZATION === $type ? $run['traces']['organization'] : $run['traces']['tenant'];
            $traceId = explode('-', $traceparent)[1];
            if (($record['headers']['traceparent'] ?? null) !== ($event['traceparent'] ?? '') || explode('-', (string) ($event['traceparent'] ?? ''))[1] !== $traceId) {
                fail(sprintf('The record of %s does not carry the trace %s of its request.', $id, $traceId));
            }
            if (ORGANIZATION === $type ? array_key_exists('tenant', $event) : ($event['tenant'] ?? null) !== $tenant) {
                fail(sprintf('The record of %s does not carry the tenant it belongs to.', $id));
            }
            // The workflow of identity provisions the tenant for alice.
            $alice = 'user:' . $run['principal'];
            if ((ORGANIZATION === $type ? [$alice, null] : ['service:identity', $alice]) !== [$event['actor'] ?? null, $event['onbehalfof'] ?? null] || 1 !== ($event['aggregateversion'] ?? null)) {
                fail(sprintf('The record of %s does not name alice and version 1 of its aggregate.', $id));
            }
            if (str_contains((string) json_encode($event), '@')) {
                fail(sprintf('The record of %s carries an email address.', $id));
            }
            $seen[$id] = ($seen[$id] ?? 0) + 1;
        }
        $wanted = match ($copies) {
            'once' => 1,
            'twice' => 2,
            default => fail("Unknown number of copies $copies."),
        };
        foreach ($run['events'] as $id => $expected) {
            if (($seen[$id] ?? 0) !== $wanted) {
                fail(sprintf('The topic has %d records of the %s event %s, expected %s.', $seen[$id] ?? 0, $expected['type'], $id, $copies));
            }
        }
        $run['offsets'] = $offsets;
        remember($run);
        printf("The topic has each of the five events of the run %s, valid, keyed by its aggregate, in the trace of its request.\n", $copies);
        break;

    case 'effects':
        $seconds = (int) ($argv[2] ?? 60);
        $run = run();
        $ids = array_keys($run['events']);
        $wanted = $run['offsets'] ?? fail('The offsets of the copies were not read.');
        $conf = new Conf();
        $conf->set('bootstrap.servers', env('KAFKA_BROKERS'));
        $conf->set('group.id', env('CONSUMER_GROUP'));
        $observer = new KafkaConsumer($conf);
        $committed = [];
        wait_until($seconds, static function () use ($observer, $wanted, &$committed): bool {
            $committed = [];
            foreach ($observer->getCommittedOffsets(array_map(static fn(int $partition): TopicPartition => new TopicPartition(TOPIC, $partition), array_keys($wanted)), 10_000) as $partition) {
                $committed[$partition->getPartition()] = $partition->getOffset();
            }
            foreach ($wanted as $partition => $offset) {
                if (($committed[$partition] ?? -1) < $offset) {
                    return false;
                }
            }

            return true;
        }, static function () use ($wanted, $seconds, &$committed): string {
            return sprintf('The consumer did not commit past the copies of the run %s within %d s: %s.', json_encode($wanted), $seconds, json_encode($committed));
        });
        // Releasing the observer closes and destroys it; KafkaConsumer::close() would leave its threads running.
        unset($observer);
        foreach (records(DEAD_LETTERS) as $record) {
            if (isset($run['events'][event_id($record['event'])])) {
                fail(sprintf('The consumer dead-lettered the event %s: %s.', event_id($record['event']), $record['headers']['dlq-reason'] ?? 'no reason'));
            }
        }
        $tenant = Ulid::fromString($run['tenant'])->toRfc4122();
        foreach (['consumer_sample', 'inbox'] as $table) {
            $rows = handled($table, $ids);
            $counts = array_count_values(array_column($rows, 'id'));
            foreach ($ids as $id) {
                if (1 !== ($counts[$id] ?? 0)) {
                    fail(sprintf('%s holds %d rows of the event %s, expected one.', $table, $counts[$id] ?? 0, $id));
                }
            }
            foreach ($rows as $row) {
                $wanted = ORGANIZATION === $run['events'][$row['id']]['type'] ? null : $tenant;
                if ($row['tenant_id'] !== $wanted) {
                    fail(sprintf('%s holds the event %s in the tenant %s, not %s.', $table, $row['id'], var_export($row['tenant_id'], true), var_export($wanted, true)));
                }
            }
        }
        echo "The consumer committed past both copies of each event of the run, dead-lettered none and handled each once, in its tenant or in none.\n";
        break;

    case 'events':
        foreach (array_keys(run()['events']) as $id) {
            echo Ulid::fromString($id)->toBase32(), "\n";
        }
        break;

    case 'trace':
        $run = run();
        $parents = static fn(array $span): array => array_column(array_filter($span['references'] ?? [], static fn(array $reference): bool => 'CHILD_OF' === $reference['refType']), 'spanID');
        $tag = static fn(array $span, string $key): mixed => array_column($span['tags'] ?? [], 'value', 'key')[$key] ?? null;
        foreach (handled('consumer_sample', array_keys($run['events'])) as $row) {
            $type = $run['events'][$row['id']]['type'];
            $eventId = Ulid::fromString($row['id'])->toBase32();
            [, $traceId, $parentId] = explode('-', ORGANIZATION === $type ? $run['traces']['organization'] : $run['traces']['tenant']);
            if ($row['trace_id'] !== $traceId) {
                fail(sprintf('The %s event %s was handled in the trace %s, not %s.', $type, $eventId, $row['trace_id'], $traceId));
            }
            $spans = [];
            $processes = [];
            $consumers = [];
            wait_until(30, static function () use ($traceId, $eventId, $type, $tag, &$spans, &$processes, &$consumers): bool {
                $answer = @file_get_contents(env('TRACES_URL') . '/select/jaeger/api/traces/' . $traceId);
                $body = false === $answer ? null : json_decode($answer, true);
                $trace = is_array($body) ? $body['data'][0] ?? null : null;
                $spans = is_array($trace) ? $trace['spans'] ?? [] : [];
                $processes = is_array($trace) ? $trace['processes'] ?? [] : [];
                $consumers = array_values(array_filter($spans, static fn(array $span): bool => 'process ' . TOPIC === $span['operationName'] && $eventId === $tag($span, 'cloudevents.event_id')));

                return count($consumers) >= 2 && (ORGANIZATION === $type || in_array('workflow tenant-provisioning', array_column($spans, 'operationName'), true));
            }, "VictoriaTraces holds no consumer span of each copy of the event $eventId, or no run of the workflow, in the trace $traceId.");
            $servers = array_values(array_filter($spans, static fn(array $span): bool => 'identity' === ($processes[$span['processID']]['serviceName'] ?? null) && [$parentId] === $parents($span)));
            if (1 !== count($servers)) {
                fail(sprintf('The trace %s has %d server spans of identity under the request of the check.', $traceId, count($servers)));
            }
            $byId = array_column($spans, null, 'spanID');
            foreach ($consumers as $span) {
                // The request wrote the event of the organization, the last activity of the workflow those of the tenant.
                $writer = $byId[$parents($span)[0] ?? ''] ?? null;
                while (ORGANIZATION !== $type && null !== $writer && ACTIVATION !== $writer['operationName']) {
                    $writer = $byId[$parents($writer)[0] ?? ''] ?? null;
                }
                for ($request = $writer; null !== $request && $servers[0]['spanID'] !== $request['spanID'];) {
                    $request = $byId[$parents($request)[0] ?? ''] ?? null;
                }
                if (null === $request || (ORGANIZATION === $type && $writer !== $request)) {
                    fail(sprintf('The consumer span %s of the %s event %s is a child of %s, not of what wrote the event below the server span %s of identity.', $span['spanID'], $type, $eventId, json_encode($parents($span)), $servers[0]['spanID']));
                }
            }
        }
        echo "Each copy of each event of the run was consumed in a span below the request of identity or the activity that wrote the event.\n";
        break;

    case 'invite':
        $seconds = (int) ($argv[2] ?? 60);
        $run = run();
        $recipient = sprintf('invitee-%s@example.com', bin2hex(random_bytes(8)));
        $answer = post(sprintf('/v1/tenants/%s/invitations', $run['tenant']), accessToken(), traceparent(), ['email' => $recipient]);
        $mail = static function (string $path): array {
            $body = @file_get_contents(env('MAIL_URL') . $path);

            return is_string($body) && is_array($json = json_decode($body, true)) ? $json : [];
        };
        $found = [];
        wait_until($seconds, static function () use ($mail, $recipient, &$found): bool {
            $found = $mail('/api/v1/search?' . http_build_query(['query' => sprintf('to:"%s"', $recipient)]))['messages'] ?? [];

            return [] !== $found;
        }, "Mailpit got no email for $recipient within $seconds s.");
        expect(1 === count($found), sprintf('Mailpit got %d emails for %s.', count($found), $recipient));
        $email = (string) ($mail('/api/v1/message/' . $found[0]['ID'])['Text'] ?? '');
        expect(1 === preg_match('~^https://app\.gm\.localtest\.me/invitation\?token=([A-Za-z0-9_-]{43})\r?$~m', $email, $matches), 'The email holds no invitation link: ' . $email);
        $token = $matches[1];
        file_put_contents(env('STATE_DIR') . '/token', $token);
        $row = connect('IDENTITY_SYSTEM_DATABASE_URL')->createQueryBuilder()->select('*')->from('invitation')->where('id = :id')->setParameter('id', Ulid::fromString(text($answer, 'id'))->toRfc4122())->executeQuery()->fetchAssociative();
        expect(is_array($row) && hash('sha256', $token) === $row['token_hash'], 'The invitation does not hold the hash of the token in the link.');
        $commands = array_values(array_filter(records(EMAILS), static fn(array $record): bool => $recipient === ($record['event']['data']['recipient'] ?? null)));
        expect(1 === count($commands), sprintf('%s holds %d commands for %s.', EMAILS, count($commands), $recipient));
        foreach (['the invitation' => $row, 'the answer' => $answer, 'the command' => $commands] as $place => $content) {
            expect(!str_contains((string) json_encode($content), $token), sprintf('The token is in %s.', $place));
        }
        printf("The invitation of %s reached Mailpit with its link, and identity holds the hash of its token only.\n", $recipient);
        break;

    case 'reads':
        $seconds = (int) ($argv[2] ?? 60);
        $run = run();
        $token = accessToken();
        $traces = ['tenant' => '', 'members' => traceparent()];
        read($run['tenant'] . '/members', $token, $traces['members']);
        $found = [];
        // A standard read may be lost, as the first ones while a broker that just started loads its coordinator, so each
        // attempt reads the tenant again.
        wait_until($seconds, static function () use ($run, $token, &$traces, &$found): bool {
            if (!isset($found['tenant'])) {
                $traces['tenant'] = traceparent();
                read($run['tenant'], $token, $traces['tenant']);
            }
            $found = [];
            foreach (records(AUDIT) as $record) {
                $route = array_search(substr((string) ($record['event']['traceparent'] ?? ''), 3, 32), array_map(static fn(string $trace): string => substr($trace, 3, 32), $traces), true);
                if (READ === ($record['event']['type'] ?? null) && false !== $route) {
                    $found[$route][] = $record;
                }
            }

            return 2 === count($found);
        }, static function () use (&$found, $seconds): string {
            return sprintf('%s holds only the reads [%s] within %d s.', AUDIT, implode(', ', array_keys($found)), $seconds);
        });
        foreach (['tenant' => ['standard', 'identity.tenant'], 'members' => ['sensitive', 'identity.user']] as $route => $expected) {
            expect(1 === count($found[$route]), sprintf('%s holds %d events of the read of %s.', AUDIT, count($found[$route]), $route));
            [$record] = $found[$route];
            // The payload tells the empty filter from an empty list.
            $event = json_decode($record['payload'], flags: JSON_THROW_ON_ERROR);
            new EventContract(CONTRACTS, READ)->assertProduced($event);
            expect([$route, ...$expected] === [$event->data->route, $event->data->tier, $event->data->resourceType], sprintf('The read of %s is %s.', $route, json_encode($event->data)));
            expect($run['tenant'] === $event->tenant && $event->subject === $record['key'], sprintf('The read of %s has another tenant or key.', $route));
            expect(($record['headers']['traceparent'] ?? null) === $event->traceparent, sprintf('The read of %s has another traceparent in its header.', $route));
        }
        echo "The standard read of the tenant and the sensitive read of its members are on the topic, once each.\n";
        break;

    case 'dropped':
        $reads = (int) ($argv[2] ?? 5);
        $run = run();
        $token = accessToken();
        $before = droppedReads();
        $slowest = 0.0;
        for ($read = 0; $read < $reads; ++$read) {
            $slowest = max($slowest, read($run['tenant'], $token, traceparent()));
        }
        expect($slowest < ANSWER_WITHIN, sprintf('A standard read took %.0f ms without a broker.', $slowest));
        $counted = 0.0;
        wait_until(60, static function () use ($before, $reads, &$counted): bool {
            $counted = droppedReads() - $before;

            return $counted >= $reads;
        }, static function () use (&$counted, $reads): string {
            return sprintf('VictoriaMetrics counts %.0f more dropped reads, expected %d.', $counted, $reads);
        });
        printf("%d standard reads answered without a broker, the slowest in %.0f ms, and VictoriaMetrics counts them as dropped.\n", $reads, $slowest);
        break;

    case 'remove':
        $file = env('STATE_DIR') . '/run.json';
        $run = is_file($file) ? json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : null;
        $identity = connect('IDENTITY_SYSTEM_DATABASE_URL');
        $organization = match (true) {
            !is_array($run) => null,
            is_string($run['organization'] ?? null) => Ulid::fromString($run['organization']),
            is_string($run['name'] ?? null) => organizationNamed($identity, $run['name']),
            default => null,
        };
        if (null === $organization) {
            echo "No run to remove.\n";
            break;
        }
        $openFga = openFgaSettings();
        $removed = $identity->transactional(static function (Connection $identity) use ($organization, $openFga): array {
            $id = $organization->toRfc4122();
            $tenants = array_map(strval(...), $identity->createQueryBuilder()->select('tenant_id')->from('tenant')->where('organization_id = :organization')->setParameter('organization', $id)->executeQuery()->fetchFirstColumn());
            $tuples = granted($identity, $organization, $tenants);
            if ([] !== $tenants) {
                $identity->createQueryBuilder()->delete('invitation')->where('tenant_id IN (:tenants)')->setParameter('tenants', $tenants, Doctrine\DBAL\ArrayParameterType::STRING)->executeStatement();
                $identity->createQueryBuilder()->delete('role')->where('tenant_id IN (:tenants)')->setParameter('tenants', $tenants, Doctrine\DBAL\ArrayParameterType::STRING)->executeStatement();
                $identity->createQueryBuilder()->delete('membership')->where('tenant_id IN (:tenants)')->setParameter('tenants', $tenants, Doctrine\DBAL\ArrayParameterType::STRING)->executeStatement();
            }
            $identity->createQueryBuilder()->delete('tenant')->where('organization_id = :organization')->setParameter('organization', $id)->executeStatement();
            $identity->createQueryBuilder()->delete('organization_admin')->where('organization_id = :organization')->setParameter('organization', $id)->executeStatement();
            $identity->createQueryBuilder()->delete('organization')->where('id = :organization')->setParameter('organization', $id)->executeStatement();
            deleteTuples($openFga, $tuples);

            return ['tenants' => count($tenants), 'tuples' => count($tuples)];
        });
        unlink($file);
        printf(
            "Removed the organization %s of the run with its admins and %s with their memberships, %s.\n",
            $organization,
            1 === $removed['tenants'] ? 'its tenant' : sprintf('its %d tenants', $removed['tenants']),
            sprintf('and their %d tuples of OpenFGA', $removed['tuples']),
        );
        break;

    default:
        fail("Unknown action $action.");
}
