<?php

declare(strict_types=1);

// The client of tests/notification/check.sh, in the notification-check container: php check.php <action> [arguments]
//   produce <batch> <kind> ...       produces a command of each kind to notification.send-email.v1, as the relay of
//                                    another service does, all to partition 0, each with a link, an address and a
//                                    trace of its own:
//       valid                        the invitation email to send; the first batch holds one of each of two tenants
//       schema-invalid               a command whose link is not sealed
//       missealed                    a command with a link that was sealed for another command
//       expired                      a command of an invitation that expired
//       refused, deferred            a valid command that the mail server is to refuse
//   resend <batch>                   the records of the batch again, as they were
//   emails <batch>                   Mailpit holds one email for each command to send, with its link, and none for others
//   dead-letters <batch>             the dead-letter topic holds each refused record once, unchanged, with its headers,
//                                    and none of the others
//   committed <batch> <seconds>      waits until the group committed the offset after the last record of the batch
//   uncommitted <batch> <seconds>    for that long, the group commits no record of the batch and dead-letters none
//   answer <code> <stage>            the mail server answers the Sender or the Recipient of every email with that code,
//                                    250 to take it
//   health                           the health endpoints answer, and nothing under /v1 does
//   hidden                           the output of the containers in output.log, the log records, the traces and the
//                                    dlq- headers hold the trace of every command, and none of their links or addresses

use GardenManager\Platform\Messaging\Secret\SecretSealer;
use RdKafka\Conf;
use RdKafka\KafkaConsumer;
use RdKafka\Message;
use RdKafka\Producer;
use RdKafka\TopicPartition;
use Symfony\Component\Uid\Ulid;

require '/srv/gm/apps/notification/vendor/autoload.php';

const EXAMPLE = '/srv/gm/contracts/events/notification/notification.invitation-email.send.v1.example.json';
const TYPE = 'notification.invitation-email.send.v1';
const TOPIC = 'notification.send-email.v1';
const DEAD_LETTERS = TOPIC . '.dlq';
const PARTITION = 0;
const PARTITIONS = 3;
const GROUP = 'notification.emails';
const DEAD = [
    'schema-invalid' => ['reason' => 'schema-invalid', 'attempts' => '0', 'message' => '/^The event is no valid notification\.invitation-email\.send\.v1: \{.*\}$/D'],
    'missealed' => ['reason' => 'unprocessable', 'attempts' => '1', 'message' => '/^The field sealedLink was not sealed for this command with the public key of this service\.$/D'],
    'expired' => ['reason' => 'unprocessable', 'attempts' => '1', 'message' => '/^The invitation expired at [0-9T:+-]+, before its email was sent\.$/D'],
    'refused' => ['reason' => 'unprocessable', 'attempts' => '1', 'message' => '/^The mail server refused the email with 550( 5\.\d+\.\d+)?\.$/D'],
    'deferred' => ['reason' => 'retries-exhausted', 'attempts' => '5', 'message' => '/^The mail server deferred the email with 451( 4\.\d+\.\d+)?\.$/D'],
];

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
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
 * @return array{status: int, body: string}
 */
function request(string $url, string $method = 'GET', ?string $body = null): array
{
    $context = stream_context_create(['http' => ['method' => $method, 'content' => $body ?? '', 'header' => "Content-Type: application/json\r\n", 'ignore_errors' => true, 'timeout' => 10]]);
    $answer = @file_get_contents($url, false, $context);
    $headers = http_get_last_response_headers() ?? [];
    preg_match('~^HTTP/\S+ (\d{3})~', $headers[0] ?? '', $status);

    return ['status' => (int) ($status[1] ?? 0), 'body' => false === $answer ? '' : $answer];
}

/**
 * @return array<array-key, mixed>
 */
function json(string $url): array
{
    $answer = request($url);
    $body = 200 === $answer['status'] ? json_decode($answer['body'], true, flags: JSON_THROW_ON_ERROR) : null;

    return is_array($body) ? $body : fail("$url answered {$answer['status']}.");
}

/**
 * @return list<array<string, mixed>>
 */
function batch(string $name): array
{
    $file = getenv('STATE_DIR') . '/' . $name . '.json';
    $batch = is_file($file) ? json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : null;

    return is_array($batch) ? $batch : fail("No batch $name was produced.");
}

/**
 * @return array<string, mixed>
 */
function command(string $kind): array
{
    $token = 'secret-' . bin2hex(random_bytes(20));
    $traceId = bin2hex(random_bytes(16));
    $recipient = 'invitee-' . bin2hex(random_bytes(8)) . '@example.com';
    $link = 'https://app.example.com/invitation?token=' . $token;
    $subject = new Ulid();
    $sealed = new SecretSealer((string) getenv('NOTIFICATION_PUBLIC_KEY'))->seal(TYPE, 'missealed' === $kind ? new Ulid() : $subject, 'sealedLink', $link);
    $event = json_decode((string) file_get_contents(EXAMPLE), true, flags: JSON_THROW_ON_ERROR);
    $event = [
        ...$event,
        'id' => new Ulid()->toBase32(),
        'subject' => $subject->toRfc4122(),
        'tenant' => new Ulid()->toBase32(),
        'traceparent' => sprintf('00-%s-%s-01', $traceId, bin2hex(random_bytes(8))),
        'data' => [
            ...$event['data'],
            'recipient' => $recipient,
            'sealedLink' => 'schema-invalid' === $kind ? $link : $sealed,
            'expiresAt' => new DateTimeImmutable('expired' === $kind ? '-1 hour' : '+7 days')->format(DATE_RFC3339),
        ],
    ];

    return [
        'kind' => $kind,
        'id' => $event['id'],
        'token' => $token,
        'recipient' => $recipient,
        'link' => $link,
        'trace' => $traceId,
        'key' => $event['subject'],
        'headers' => ['traceparent' => $event['traceparent'], 'content-type' => 'application/cloudevents+json; charset=UTF-8'],
        'value' => json_encode($event, JSON_THROW_ON_ERROR),
    ];
}

/**
 * @param list<array<string, mixed>> $commands
 */
function send(string $name, array $commands): void
{
    $offsets = [];
    $conf = new Conf();
    $conf->set('bootstrap.servers', (string) getenv('KAFKA_BROKERS'));
    $conf->set('enable.idempotence', 'true');
    $conf->setDrMsgCb(static function (Producer $producer, Message $message) use (&$offsets): void {
        RD_KAFKA_RESP_ERR_NO_ERROR === $message->err || fail('The broker refused a record: ' . $message->errstr());
        $offsets[] = $message->offset;
    });
    $producer = new Producer($conf);
    $topic = $producer->newTopic(TOPIC);
    foreach ($commands as $command) {
        $topic->producev(PARTITION, 0, $command['value'], $command['key'], $command['headers']);
    }
    $producer->flush(30_000);
    count($offsets) === count($commands) || fail('The broker did not confirm every record.');
    foreach ($offsets as $index => $offset) {
        $commands[$index]['offset'] = $offset;
    }
    file_put_contents(getenv('STATE_DIR') . '/' . $name . '.json', json_encode($commands, JSON_THROW_ON_ERROR));
}

/**
 * Every record of the dead-letter topic.
 *
 * @return list<Message>
 */
function dead_letters(): array
{
    $conf = new Conf();
    $conf->set('bootstrap.servers', (string) getenv('KAFKA_BROKERS'));
    $conf->set('group.id', 'notification-check-' . bin2hex(random_bytes(6)));
    $conf->set('enable.auto.commit', 'false');
    $conf->set('enable.partition.eof', 'true');
    $consumer = new KafkaConsumer($conf);
    $consumer->assign(array_map(static fn(int $partition): TopicPartition => new TopicPartition(DEAD_LETTERS, $partition, RD_KAFKA_OFFSET_BEGINNING), range(0, PARTITIONS - 1)));
    $records = [];
    $ended = [];
    $deadline = microtime(true) + 30;
    while (count($ended) < PARTITIONS) {
        microtime(true) < $deadline || fail('Reading the dead letters took longer than 30 s.');
        $message = $consumer->consume(1000);
        if (RD_KAFKA_RESP_ERR__PARTITION_EOF === $message->err) {
            $ended[$message->partition] = true;
        } elseif (RD_KAFKA_RESP_ERR_NO_ERROR === $message->err) {
            $records[] = $message;
        } elseif (RD_KAFKA_RESP_ERR__TIMED_OUT !== $message->err) {
            fail('Reading the dead letters failed: ' . $message->errstr());
        }
    }

    // Returning releases the consumer, which closes and destroys it; KafkaConsumer::close() would leave its threads running.
    return $records;
}

function committed(): int
{
    // Destroyed when PHP frees its statics at the exit; KafkaConsumer::close() would leave its threads running.
    static $observer = null;
    if (null === $observer) {
        $conf = new Conf();
        $conf->set('bootstrap.servers', (string) getenv('KAFKA_BROKERS'));
        $conf->set('group.id', GROUP);
        $observer = new KafkaConsumer($conf);
    }

    return $observer->getCommittedOffsets([new TopicPartition(TOPIC, PARTITION)], 10_000)[0]->getOffset();
}

/**
 * The dead letters of a record, by the position of its original.
 *
 * @param list<Message>        $letters
 * @param array<string, mixed> $command
 *
 * @return list<Message>
 */
function letters_of(array $letters, array $command): array
{
    return array_values(array_filter($letters, static fn(Message $letter): bool => ($letter->headers['dlq-partition'] ?? null) === (string) PARTITION
        && ($letter->headers['dlq-offset'] ?? null) === (string) $command['offset']));
}

[, $action, $name] = $argv + [1 => '', 2 => ''];
$arguments = array_slice($argv, 3);

switch ($action) {
    case 'produce':
        $commands = array_map(command(...), $arguments);
        if ('valid' === $name) {
            $commands[] = command('valid');
        }
        send($name, $commands);
        break;

    case 'resend':
        send($name, batch($name));
        break;

    case 'emails':
        foreach (batch($name) as $command) {
            $found = json(getenv('MAIL_URL') . '/api/v1/search?' . http_build_query(['query' => 'to:"' . $command['recipient'] . '"']));
            $expected = 'valid' === $command['kind'] ? 1 : 0;
            $count = count($found['messages'] ?? []);
            $expected === $count || fail("The {$command['kind']} command {$command['id']} sent $count emails, not $expected.");
            if (0 === $expected) {
                continue;
            }
            $email = json(getenv('MAIL_URL') . '/api/v1/message/' . $found['messages'][0]['ID']);
            foreach (['HTML' => 'href="' . $command['link'] . '"', 'Text' => $command['link'], 'Subject' => 'Alex Gardener invited you to Riverside Garden', 'MessageID' => strtolower($command['id']) . '@'] as $field => $expectation) {
                str_contains((string) $email[$field], $expectation) || fail("The $field of the email of {$command['id']} lacks $expectation.");
            }
        }
        break;

    case 'dead-letters':
        $letters = dead_letters();
        foreach (batch($name) as $command) {
            $found = letters_of($letters, $command);
            $dead = DEAD[$command['kind']] ?? null;
            if (null === $dead) {
                [] === $found || fail("The {$command['kind']} command {$command['id']} is a dead letter.");

                continue;
            }
            1 === count($found) || fail("The {$command['kind']} command {$command['id']} has " . count($found) . ' dead letters, not one.');
            $headers = $found[0]->headers;
            $found[0]->payload === $command['value'] && $found[0]->key === $command['key'] || fail("The dead letter of {$command['id']} is not the record it was.");
            array_intersect_key($headers, $command['headers']) == $command['headers'] || fail("The dead letter of {$command['id']} lost a header.");
            $dead['reason'] === $headers['dlq-reason'] && $dead['attempts'] === $headers['dlq-attempts'] && GROUP === $headers['dlq-group'] && 1 === preg_match($dead['message'], $headers['dlq-message'])
                || fail("The dead letter of the {$command['kind']} command has the headers " . json_encode($headers));
        }
        break;

    case 'committed':
        $last = max(array_column(batch($name), 'offset'));
        wait_until((int) $arguments[0], static fn(): bool => committed() > $last, "The group did not commit the batch $name within $arguments[0] s.");
        break;

    case 'uncommitted':
        $first = min(array_column(batch($name), 'offset'));
        $deadline = microtime(true) + (int) $arguments[0];
        while (microtime(true) < $deadline) {
            committed() <= $first || fail("The group committed a record of the batch $name.");
            usleep(500_000);
        }
        $letters = dead_letters();
        foreach (batch($name) as $command) {
            [] === letters_of($letters, $command) || fail("The command {$command['id']} is a dead letter.");
        }
        break;

    case 'answer':
        $answer = request(getenv('MAIL_URL') . '/api/v1/chaos', 'PUT', json_encode([$arguments[0] => ['ErrorCode' => '250' === $name ? 451 : (int) $name, 'Probability' => '250' === $name ? 0 : 100]], JSON_THROW_ON_ERROR));
        200 === $answer['status'] || fail('Mailpit refused the chaos settings: ' . $answer['body']);
        break;

    case 'health':
        $service = (string) getenv('SERVICE_URL');
        wait_until(60, static fn(): bool => 200 === request($service . '/health/live')['status'], 'The service does not answer /health/live.');
        ['status' => 'pass', 'checks' => ['database' => 'pass']] === json($service . '/health/ready') || fail('The service is not ready.');
        foreach (['/v1', '/v1/emails', '/', '/v1/tenants/' . new Ulid()->toBase32() . '/emails'] as $path) {
            404 === request($service . $path)['status'] || fail("The service answers $path.");
        }
        break;

    case 'hidden':
        $commands = [];
        foreach (glob(getenv('STATE_DIR') . '/*.json') ?: [] as $file) {
            array_push($commands, ...batch(basename($file, '.json')));
        }
        count($commands) >= 8 || fail('There are fewer batches than the check produced.');
        $traces = '';
        foreach ($commands as $command) {
            $trace = '';
            wait_until(60, static function () use ($command, &$trace): bool {
                $trace = request(getenv('TRACES_URL') . '/select/jaeger/api/traces/' . $command['trace'])['body'];

                return str_contains($trace, '"process ' . TOPIC . '"');
            }, "The trace of the {$command['kind']} command {$command['id']} has no span of its consumer.");
            $traces .= $trace;
        }
        $places = [
            'the output of the containers' => (string) file_get_contents(getenv('STATE_DIR') . '/output.log'),
            'the log records' => request(getenv('LOGS_URL') . '/select/logsql/query?' . http_build_query(['query' => '_time:1h', 'limit' => 100000]))['body'],
        ];
        foreach ($places as $place => $content) {
            foreach ($commands as $command) {
                str_contains($content, (string) $command['trace']) || fail("The {$command['kind']} command {$command['id']} left no line of its trace in $place, so its search proves nothing.");
            }
        }
        $places['the traces'] = $traces;
        $places['the dlq- headers'] = implode("\n", array_map(static fn(Message $letter): string => json_encode($letter->headers, JSON_THROW_ON_ERROR), dead_letters()));
        str_contains($places['the dlq- headers'], 'dlq-message') || fail('There are no dead letters.');
        foreach ($places as $place => $content) {
            foreach ($commands as $command) {
                foreach (['token', 'recipient'] as $secret) {
                    !str_contains($content, (string) $command[$secret]) || fail("The $secret of the {$command['kind']} command {$command['id']} is in $place.");
                }
            }
        }
        break;

    default:
        fail('Unknown action.');
}
