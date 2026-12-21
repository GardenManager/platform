<?php

declare(strict_types=1);

// The client of tests/relay/check.sh, in the relay-check container: php check.php <action> [arguments]
//   setup                              creates the outbox of platform_test, empty
//   write <batch> <aggregates> <versions> [together]
//                                      writes the versions of each aggregate, interleaved, in two tenants and a
//                                      transaction each, or together in one transaction of one tenant
//   overlap <batch>                    writes an event whose transaction commits after a later event was published
//   largest <batch>                    writes an event as long as the default limit of the emitter
//   drained <seconds>                  waits until the outbox is empty
//   pending                            prints the number of unpublished and of marked rows
//   topic <batch> <copies>             checks the records of a batch on the topic: once, twice or at-least-once
//   lag-rises                          checks that the highest outbox.lag in VictoriaMetrics rises
//   leaders                            prints the number of relays that VictoriaMetrics has a sample of from the
//                                      last 5 s and how many of them lead
//   log-lines [<facility>:<level> ...] checks the log of a relay on the standard input: JSON lines of the service,
//                                      those of librdkafka with their facility, and one of librdkafka for each pair
//   alert <name> pending|firing|inactive <seconds>
//                                      waits until vmalert reports the alert of the relays in that state
//   fired <name> <seconds>             prints how many evaluations of the last seconds found the alert firing
//   latest <metric>                    prints the highest of the samples VictoriaMetrics answers for the metric without a
//                                      window, the last of each series for 5 minutes after it stopped

use Doctrine\DBAL\Connection;
use GardenManager\Platform\Messaging\Outbox\OutboxEmitter;
use GardenManager\Platform\Messaging\Tests\Fixture\LogLines;
use GardenManager\Platform\Messaging\Tests\Fixture\OutboxTable;
use RdKafka\Conf;
use RdKafka\KafkaConsumer;
use RdKafka\TopicPartition;
use Symfony\Component\Uid\Ulid;

require '/srv/gm/packages/platform-messaging/vendor/autoload.php';

const PARTITIONS = 3;

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

/**
 * @return array<string, array{aggregate: string, version: int, sha256?: string}> by event id in RFC 4122 form
 */
function batch(string $name): array
{
    $file = getenv('STATE_DIR') . '/' . $name . '.json';
    $batch = is_file($file) ? json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : null;

    return is_array($batch) ? $batch : fail("No batch $name was written.");
}

/**
 * @param array<string, array{aggregate: string, version: int, sha256?: string}> $events
 */
function remember(string $name, array $events): void
{
    file_put_contents(getenv('STATE_DIR') . '/' . $name . '.json', json_encode($events, JSON_THROW_ON_ERROR));
}

function count_rows(string $condition): int
{
    $system = OutboxTable::system();
    try {
        return (int) $system->createQueryBuilder()->select('count(*)')->from('outbox')->where($condition)->executeQuery()->fetchOne();
    } finally {
        $system->close();
    }
}

/**
 * Every record of the topic, in the order of each partition.
 *
 * @return list<array{partition: int, offset: int, key: ?string, headers: array<string, string>, sha256: string, event: array<string, mixed>}>
 */
function records(): array
{
    $conf = new Conf();
    $conf->set('bootstrap.servers', (string) getenv('KAFKA_BROKERS'));
    $conf->set('group.id', 'relay-check-' . bin2hex(random_bytes(6)));
    $conf->set('enable.auto.commit', 'false');
    $conf->set('enable.partition.eof', 'true');
    $consumer = new KafkaConsumer($conf);
    $partitions = [];
    for ($partition = 0; $partition < PARTITIONS; ++$partition) {
        $partitions[] = new TopicPartition(OutboxTable::TOPIC, $partition, RD_KAFKA_OFFSET_BEGINNING);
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
            $records[] = ['partition' => $message->partition, 'offset' => $message->offset, 'key' => $message->key, 'headers' => $message->headers ?? [], 'sha256' => hash('sha256', (string) $message->payload), 'event' => is_array($event) ? $event : []];
        } elseif (RD_KAFKA_RESP_ERR__TIMED_OUT !== $message->err) {
            fail('Reading the topic failed: ' . $message->errstr());
        }
    }
    // Returning releases the consumer, which closes and destroys it; KafkaConsumer::close() would leave its threads running.
    return $records;
}

function wait_until(int $seconds, callable $condition, string $failure): void
{
    $deadline = microtime(true) + $seconds;
    while (!$condition()) {
        if (microtime(true) > $deadline) {
            fail($failure);
        }
        usleep(200_000);
    }
}

/**
 * The latest sample of each series a query of VictoriaMetrics finds.
 *
 * @return list<float>
 */
function metric(string $query): array
{
    // Without latency_offset an instant query hides the samples of the last 30 s and answers older ones.
    $answer = file_get_contents(getenv('METRICS_URL') . '/api/v1/query?' . http_build_query(['query' => $query, 'latency_offset' => '1ms']));
    $body = false === $answer ? null : json_decode($answer, true, flags: JSON_THROW_ON_ERROR);
    $samples = [];
    foreach (is_array($body) ? $body['data']['result'] ?? [] : [] as $result) {
        $samples[] = (float) $result['value'][1];
    }

    return $samples;
}

/**
 * @return array<mixed>
 */
function get(string $url): array
{
    $answer = file_get_contents($url);
    $body = false === $answer ? null : json_decode($answer, true, flags: JSON_THROW_ON_ERROR);

    return is_array($body) ? $body : fail("$url answered no JSON object.");
}

/**
 * The pending and firing alerts of a rule for the service of the relays.
 *
 * @return list<array<mixed>>
 */
function alerts(string $name): array
{
    $alerts = get(getenv('VMALERT_URL') . '/api/v1/alerts')['data']['alerts'] ?? [];

    return array_values(array_filter(
        is_array($alerts) ? $alerts : [],
        static fn(mixed $alert): bool => is_array($alert) && $name === ($alert['name'] ?? null) && getenv('OTEL_SERVICE_NAME') === ($alert['labels']['service.name'] ?? null),
    ));
}

/**
 * Writes an event in a tenant transaction of its own, or in the one open on $app.
 *
 * @return array<string, array{aggregate: string, version: int}>
 */
function write(Connection $app, Ulid $tenant, Ulid $aggregate, int $version): array
{
    $id = $app->isTransactionActive()
        ? OutboxTable::insert($app, $tenant, $aggregate, $version)
        : OutboxTable::write($app, $tenant, $aggregate, $version);

    return [$id->toRfc4122() => ['aggregate' => $aggregate->toRfc4122(), 'version' => $version]];
}

$action = $argv[1] ?? fail('Usage: check.php <action> [arguments]');
switch ($action) {
    case 'setup':
        OutboxTable::create();
        echo "The outbox of platform_test is empty.\n";
        break;

    case 'write':
        [, , $name, $aggregates, $versions, $together] = $argv + [4 => '1', 5 => null];
        if (null !== $together && 'together' !== $together) {
            fail('Usage: check.php write <batch> <aggregates> <versions> [together]');
        }
        $app = OutboxTable::app();
        $tenant = new Ulid();
        $tenants = null === $together ? [$tenant, new Ulid()] : [$tenant, $tenant];
        $ids = [];
        for ($index = 0; $index < (int) $aggregates; ++$index) {
            $ids[] = new Ulid();
        }
        $events = [];
        if (null !== $together) {
            OutboxTable::begin($app, $tenant);
        }
        for ($version = 1; $version <= (int) $versions; ++$version) {
            foreach ($ids as $index => $aggregate) {
                $events += write($app, $tenants[$index % 2], $aggregate, $version);
            }
        }
        if (null !== $together) {
            $app->commit();
        }
        $app->close();
        remember($name, $events);
        printf("Wrote %d events of %d aggregates.\n", count($events), count($ids));
        break;

    case 'overlap':
        $name = $argv[2] ?? fail('Usage: check.php overlap <batch>');
        $tenant = new Ulid();
        $late = OutboxTable::app();
        $early = OutboxTable::app();
        OutboxTable::begin($late, $tenant);
        $lateAggregate = new Ulid();
        $lateId = OutboxTable::insert($late, $tenant, $lateAggregate, 1);
        $events = write($early, $tenant, new Ulid(), 1);
        // The late event stays invisible until its transaction commits, so the published early one leaves no row.
        wait_until(30, static fn(): bool => 0 === count_rows('true'), 'The relay did not publish the event that committed first.');
        $late->commit();
        $events[$lateId->toRfc4122()] = ['aggregate' => $lateAggregate->toRfc4122(), 'version' => 1];
        $late->close();
        $early->close();
        remember($name, $events);
        echo "The event of the lower position committed after the relay had published the higher one.\n";
        break;

    case 'largest':
        $name = $argv[2] ?? fail('Usage: check.php largest <batch>');
        $app = OutboxTable::app();
        $tenant = new Ulid();
        $aggregate = new Ulid();
        $createdAt = new DateTimeImmutable();
        $id = OutboxTable::write($app, $tenant, $aggregate, 1, $createdAt, OutboxEmitter::DEFAULT_MAX_EVENT_BYTES);
        $app->close();
        $payload = OutboxTable::payload($id, $tenant, $aggregate, 1, $createdAt, OutboxEmitter::DEFAULT_MAX_EVENT_BYTES);
        remember($name, [$id->toRfc4122() => ['aggregate' => $aggregate->toRfc4122(), 'version' => 1, 'sha256' => hash('sha256', $payload)]]);
        printf("Wrote an event of %d bytes.\n", OutboxEmitter::DEFAULT_MAX_EVENT_BYTES);
        break;

    case 'drained':
        $seconds = (int) ($argv[2] ?? 60);
        wait_until($seconds, static fn(): bool => 0 === count_rows('true'), "The outbox still has rows after $seconds s.");
        echo "The outbox is empty.\n";
        break;

    case 'pending':
        printf("%d %d\n", count_rows('published_at IS NULL'), count_rows('published_at IS NOT NULL'));
        break;

    case 'topic':
        [, , $name, $copies] = $argv + [3 => 'once'];
        $batch = batch($name);
        $seen = [];
        $versions = [];
        foreach (records() as $record) {
            $event = $record['event'];
            $id = isset($event['id']) && is_string($event['id']) ? Ulid::fromString($event['id'])->toRfc4122() : '';
            if (!isset($batch[$id])) {
                continue;
            }
            $expected = $batch[$id];
            if ($record['key'] !== $expected['aggregate'] || ($event['subject'] ?? null) !== $expected['aggregate']) {
                fail("The record of $id is not keyed by its aggregate.");
            }
            if (($record['headers']['traceparent'] ?? null) !== OutboxTable::TRACEPARENT || ($event['traceparent'] ?? null) !== OutboxTable::TRACEPARENT) {
                fail("The record of $id does not carry the trace context of its event in its traceparent header.");
            }
            if (!str_starts_with($record['headers']['content-type'] ?? '', 'application/cloudevents+json')) {
                fail("The record of $id is not a structured CloudEvent.");
            }
            if (isset($expected['sha256']) && $record['sha256'] !== $expected['sha256']) {
                fail("The record of $id is not the JSON of its event, byte for byte.");
            }
            $seen[$id] = ($seen[$id] ?? 0) + 1;
            if (1 === $seen[$id]) {
                $previous = $versions[$expected['aggregate']] ?? 0;
                if ($expected['version'] !== $previous + 1) {
                    fail(sprintf('Version %d of %s arrived after version %d.', $expected['version'], $expected['aggregate'], $previous));
                }
                $versions[$expected['aggregate']] = $expected['version'];
            }
        }
        foreach (array_keys($batch) as $id) {
            $count = $seen[$id] ?? 0;
            $wanted = match ($copies) {
                'once' => 1 === $count,
                'twice' => 2 === $count,
                'at-least-once' => $count >= 1,
                default => fail("Unknown number of copies $copies."),
            };
            if (!$wanted) {
                fail("The topic has $count records of $id, expected $copies.");
            }
        }
        printf("The topic has every event of %s %s, each aggregate in version order.\n", $name, $copies);
        break;

    case 'lag-rises':
        $query = 'max({__name__="outbox.lag"})';
        $first = 0.0;
        wait_until(30, static function () use ($query, &$first): bool {
            $first = max([0.0, ...metric($query)]);

            return $first > 0;
        }, 'VictoriaMetrics shows no outbox lag.');
        // VictoriaMetrics shows a sample some seconds after the relay exported it, later for some than for others.
        $deadline = microtime(true) + 15;
        do {
            usleep(500_000);
            $second = max([0.0, ...metric($query)]);
        } while ($second < $first + 3 && microtime(true) < $deadline);
        if ($second < $first + 3) {
            fail(sprintf('The outbox lag rose only from %.1f s to %.1f s in 15 s.', $first, $second));
        }
        printf("The outbox lag rose from %.1f s to %.1f s.\n", $first, $second);
        break;

    case 'leaders':
        $flags = metric('last_over_time({__name__="outbox.leader"}[5s])');
        printf("%d %d\n", count($flags), array_sum($flags));
        break;

    case 'alert':
        [, , $name, $state, $seconds] = $argv + [null, null, '', '', '60'];
        $last = [];
        wait_until((int) $seconds, static function () use ($name, $state, &$last): bool {
            $last = alerts($name);
            if ('inactive' === $state) {
                return [] === $last;
            }

            return [] !== array_filter($last, static fn(array $alert): bool => $state === ($alert['state'] ?? null));
        }, sprintf('The alert %s is not %s within %d s: %s', $name, $state, $seconds, json_encode($last)));
        echo "The alert $name is $state.\n";
        break;

    case 'fired':
        [, , $name, $seconds] = $argv + [null, null, '', '60'];
        $query = sprintf('count_over_time(ALERTS{alertname="%s", alertstate="firing"}[%ds])', $name, (int) $seconds);
        echo (int) array_sum(metric($query)), "\n";
        break;

    case 'latest':
        $name = $argv[2] ?? fail('Usage: check.php latest <metric>');
        $values = metric(sprintf('{__name__="%s"}', $name));
        echo [] === $values ? 'none' : max($values), "\n";
        break;

    case 'log-lines':
        try {
            echo LogLines::check((string) stream_get_contents(STDIN), array_values(array_slice($argv, 2))), "\n";
        } catch (RuntimeException $exception) {
            fail($exception->getMessage());
        }
        break;

    default:
        fail("Unknown action $action.");
}
