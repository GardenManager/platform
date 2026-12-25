<?php

declare(strict_types=1);

/*
 * The recorded histories of the workflows, contracts/temporal/<service>/<workflow type>/<path>.json:
 *   histories.php write <directory> <path>   reads the JSON of a run from the standard input, as the CLI of Temporal shows it,
 *                                            and writes it to its place in the directory, without the traces of the machine
 *                                            that it ran on; refuses an open run and anything but ids
 *   histories.php registered <service>       the workflow and activity types of the service, tests aside, or with
 *                                            --fixtures all of them, as "<kind> <service> <type>" lines
 *   histories.php replay <service> <type>... replays every history of these workflows in the RoadRunner of this container
 *   histories.php complete <directory>       reads the lines of registered of all services from the standard input and requires
 *                                            a history of each workflow and a history in which each activity was scheduled
 */

use Temporal\Internal\Declaration\Reader\ActivityReader;
use Temporal\Testing\Replay\Exception\ReplayerException;
use Temporal\Testing\Replay\WorkflowReplayer;

const HISTORIES = '/srv/gm/contracts/temporal';
const ID = '(?:[0-9A-HJKMNP-TV-Z]{26}|[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})';
const TIME = '\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})';
const NAME = '[a-z][a-z0-9]*(?:[-_][a-z0-9]+)*';
const CODE = '[A-Za-z][A-Za-z0-9_]*(?:[\\\\.-][A-Za-z0-9_]+)*';
// What Temporal writes as the details of an activity that was cancelled while it waited for its next attempt.
const NOT_STARTED = 'ACTIVITY_ID_NOT_STARTED';
// The form of every string outside a payload, by the name of its field. The check refuses a field that is not here.
const FIELDS = [
    '/^(?:eventId|taskId|activityId|timerId|historySizeBytes|\w+EventId)$/D' => '\d+',
    '/^\w+RunId$/D' => ID,
    '/^workflowId$/D' => NAME . '(?:/(?:' . ID . '|\d{1,6}))+',
    '/^\w+Time$/D' => TIME,
    '/^\w+(?:Timeout|Interval|Backoff)$/D' => '\d+(?:\.\d+)?s',
    '/^(?:eventType|timeoutType|kind|cause|\w+State|\w+Policy|\w+Initiator|initiator)$/D' => '[A-Z]+(?:_[A-Z]+)+',
    '/^(?:name|type|markerName|sdkName|nonRetryableErrorTypes)$/D' => CODE,
    '/^sdkVersion$/D' => '\d+(?:\.\d+)+',
    '/^namespace$/D' => NAME,
    '/^source$/D' => 'PHP_SDK|GoSDK|Server',
    '/^message$/D' => '(?:' . CODE . ' (?:failed with|could not reach what it needs:) ' . CODE . '\.'
        . '|activity error|activity (?:StartToClose|ScheduleToClose|ScheduleToStart|Heartbeat) timeout|canceled|child workflow execution error)',
];
const ENDS = [
    'EVENT_TYPE_WORKFLOW_EXECUTION_COMPLETED',
    'EVENT_TYPE_WORKFLOW_EXECUTION_FAILED',
    'EVENT_TYPE_WORKFLOW_EXECUTION_CANCELED',
    'EVENT_TYPE_WORKFLOW_EXECUTION_CONTINUED_AS_NEW',
];

function fail(string $message): never
{
    fwrite(\STDERR, 'FAIL  ' . $message . "\n");
    exit(1);
}

function history(string $json, string $name): stdClass
{
    try {
        $history = json_decode($json, flags: JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        $history = null;
    }
    if (!$history instanceof stdClass || !isset($history->events[0]->workflowExecutionStartedEventAttributes->workflowType->name)) {
        fail(sprintf('%s is not the history of a workflow.', $name));
    }

    return $history;
}

/**
 * Removes what tells the machine and the processes of the run apart, which a replay does not read.
 */
function strip(mixed $node): void
{
    if (is_array($node)) {
        array_walk($node, strip(...));
    }
    if (!$node instanceof stdClass) {
        return;
    }
    unset($node->identity, $node->requestId, $node->stackTrace, $node->workerVersion, $node->buildId);
    if ('TASK_QUEUE_KIND_STICKY' === ($node->kind ?? null)) {
        $node->name = $node->normalName;
        $node->kind = 'TASK_QUEUE_KIND_NORMAL';
        unset($node->normalName);
    }
    foreach (get_object_vars($node) as $value) {
        strip($value);
    }
}

/**
 * What a history holds besides ids, times, sizes and names of the code, or null.
 *
 * @param string $field the name of the field that holds the node
 * @param bool   $named whether a payload here may hold a name of the code, such as the case of an enum or a version
 */
function surplus(mixed $node, string $field = '', bool $named = false): ?string
{
    if (is_string($node)) {
        $form = array_find(FIELDS, static fn(string $form, string $fields): bool => 1 === preg_match($fields, $field));

        return null !== $form && 1 === preg_match('~^(?:' . $form . ')$~D', $node) ? null : sprintf('%s: %s', $field, $node);
    }
    if (is_array($node)) {
        foreach ($node as $value) {
            $found = surplus($value, $field, $named);
            if (null !== $found) {
                return $found;
            }
        }
    }
    if (!$node instanceof stdClass) {
        return null;
    }
    if (isset($node->metadata)) {
        return payloadSurplus($node, $named);
    }
    foreach (get_object_vars($node) as $key => $value) {
        if (1 !== preg_match('/^_?' . CODE . '$/D', (string) $key)) {
            return sprintf('the field %s', $key);
        }
        $found = surplus($value, (string) $key, $named || in_array($key, ['markerRecordedEventAttributes', 'upsertWorkflowSearchAttributesEventAttributes'], true));
        if (null !== $found) {
            return $found;
        }
    }

    return null;
}

function payloadSurplus(stdClass $payload, bool $named): ?string
{
    if ([] !== array_diff(array_keys(get_object_vars($payload)), ['metadata', 'data'])) {
        return 'a payload with ' . implode(', ', array_keys(get_object_vars($payload)));
    }
    foreach (get_object_vars($payload->metadata) as $key => $value) {
        $value = (string) base64_decode((string) $value, true);
        if (1 !== preg_match('/^' . CODE . '$/D', (string) $key) || 1 !== preg_match('~^(?:' . CODE . '|[a-z]+/[a-z]+)$~D', $value)) {
            return sprintf('the metadata %s: %s', $key, $value);
        }
    }
    if (!isset($payload->data)) {
        return null;
    }
    $data = (string) base64_decode((string) $payload->data, true);
    $value = json_decode($data, true);
    if (is_array($value) && ['traceparent'] === array_keys($value)) {
        return 1 === preg_match('/^00-[0-9a-f]{32}-[0-9a-f]{16}-[0-9a-f]{2}$/D', (string) $value['traceparent']) ? null : $data;
    }

    return JSON_ERROR_NONE === json_last_error() && holdsIds($value, $named || isset($payload->metadata->{'symfony.serializer.type'})) ? null : $data;
}

function holdsIds(mixed $value, bool $named): bool
{
    return match (true) {
        is_array($value) => array_all($value, static fn(mixed $item, int|string $key): bool => (is_int($key) || 1 === preg_match('/^[a-z][A-Za-z0-9]*$/D', $key)) && holdsIds($item, $named)),
        is_string($value) => 1 === preg_match('/^(?:' . ID . '|' . TIME . '|' . NOT_STARTED . ($named ? '|' . NAME : '') . ')$/D', $value),
        // A larger number may be a telephone number.
        is_int($value) => abs($value) < 1_000_000,
        is_float($value) => false,
        default => true,
    };
}

/**
 * Fails unless the history is of a run that ended by itself and holds ids only.
 */
function assertRecordable(stdClass $history, string $name): void
{
    $end = array_last($history->events)->eventType ?? '';
    if (!in_array($end, ENDS, true)) {
        fail(sprintf('%s is of a run that did not end by itself: its last event is %s.', $name, $end));
    }
    $surplus = surplus($history);
    if (null !== $surplus) {
        fail(sprintf('%s holds more than ids: %s', $name, $surplus));
    }
}

/**
 * The classes that the worker of the service in this container registers, by the first of their types.
 *
 * @return array<string, class-string>
 */
function classes(string $kind): array
{
    exec('php bin/console --no-ansi debug:temporal:' . $kind . ' 2>/dev/null', $lines, $status);
    if (0 !== $status) {
        fail(sprintf('debug:temporal:%s fails.', $kind));
    }
    preg_match_all('/^\s*(\S+)\s+(GardenManager\\\\\S+)/m', implode("\n", $lines), $rows, PREG_SET_ORDER);

    return array_column($rows, 2, 1);
}

[, $command, $argument] = $argv + [null, null, null];
switch (null === $argument ? null : $command) {
    case 'write':
        $path = $argv[3] ?? '';
        if (1 !== preg_match('/^' . NAME . '$/D', $path)) {
            fail(sprintf('"%s" does not name a path of a workflow, such as completed or failed.', $path));
        }
        $history = history((string) stream_get_contents(\STDIN), 'The input');
        strip($history);
        assertRecordable($history, 'The input');
        $started = $history->events[0]->workflowExecutionStartedEventAttributes;
        $directory = sprintf('%s/%s/%s', $argument, $started->taskQueue->name, $started->workflowType->name);
        if (!is_dir($directory) && !mkdir($directory, recursive: true)) {
            fail(sprintf('%s cannot be created.', $directory));
        }
        $file = $directory . '/' . $path . '.json';
        if (false === file_put_contents($file, json_encode($history, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n")) {
            fail(sprintf('%s cannot be written.', $file));
        }
        echo $file, "\n";
        break;

    case 'registered':
        require 'vendor/autoload.php';
        $registered = static fn(string $class): bool => in_array('--fixtures', $argv, true) || !str_contains($class, '\Tests\\');
        foreach (array_filter(classes('workflows'), $registered) as $type => $class) {
            printf("workflow %s %s\n", $argument, $type);
        }
        $reader = new ActivityReader(new Spiral\Attributes\AttributeReader());
        foreach (array_filter(classes('activities'), $registered) as $class) {
            foreach ($reader->fromClass($class) as $activity) {
                printf("activity %s %s\n", $argument, $activity->getID());
            }
        }
        break;

    case 'replay':
        require 'vendor/autoload.php';
        $failed = false;
        $replayer = new WorkflowReplayer();
        foreach (array_slice($argv, 3) as $type) {
            foreach (glob(sprintf('%s/%s/%s/*.json', HISTORIES, $argument, $type)) ?: [] as $file) {
                $name = 'contracts/temporal' . substr($file, strlen(HISTORIES));
                try {
                    $replayer->replayFromJSON($type, $file);
                    printf("ok    %s replays %s\n", $type, $name);
                } catch (ReplayerException $exception) {
                    $failed = true;
                    fprintf(\STDERR, "FAIL  The workflow %s of %s does not replay %s:\n      %s\n", $type, $argument, $name, trim($exception->getMessage()));
                }
            }
        }
        exit($failed ? 1 : 0);

    case 'complete':
        $missing = ['workflow' => [], 'activity' => []];
        foreach (explode("\n", trim((string) stream_get_contents(\STDIN))) as $line) {
            if ('' !== $line) {
                [$kind, $service, $type] = explode(' ', $line);
                $missing[$kind][$service . ' ' . $type] = [$type, $service];
            }
        }
        $workflows = $missing['workflow'];
        $errors = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($argument, FilesystemIterator::SKIP_DOTS));
        foreach (iterator_to_array($files) as $file) {
            $name = substr($file->getPathname(), strlen($argument) + 1);
            $history = history((string) file_get_contents($file->getPathname()), $name);
            $recorded = json_encode($history, JSON_THROW_ON_ERROR);
            strip($history);
            if ($recorded !== json_encode($history, JSON_THROW_ON_ERROR)) {
                $errors[] = sprintf('%s names the machine it ran on; record it with make record-history.', $name);
            }
            assertRecordable($history, $name);
            $started = $history->events[0]->workflowExecutionStartedEventAttributes;
            [$service, $type] = [$started->taskQueue->name, $started->workflowType->name];
            if (1 !== preg_match(sprintf('~^%s/%s/%s\.json$~D', preg_quote($service), preg_quote($type), NAME), $name)) {
                $errors[] = sprintf('%s is a history of the workflow %s of %s and belongs into %3$s/%2$s.', $name, $type, $service);
            }
            if (!isset($workflows[$service . ' ' . $type])) {
                $errors[] = sprintf('%s is of a workflow that %s does not register.', $name, $service);
            }
            unset($missing['workflow'][$service . ' ' . $type]);
            foreach ($history->events as $event) {
                $scheduled = $event->activityTaskScheduledEventAttributes ?? null;
                if (null !== $scheduled) {
                    unset($missing['activity'][$scheduled->taskQueue->name . ' ' . $scheduled->activityType->name]);
                }
            }
        }
        foreach ($missing['workflow'] as [$type, $service]) {
            $errors[] = sprintf('The workflow %s of %s has no history in contracts/temporal/%2$s/%1$s.', $type, $service);
        }
        foreach ($missing['activity'] as [$type, $service]) {
            $errors[] = sprintf('No history schedules the activity %s of %s.', $type, $service);
        }
        if ([] !== $errors) {
            fail(implode("\nFAIL  ", $errors) . "\n      Record a run of the local stack: make record-history workflow=<workflow id> name=<path>");
        }
        break;

    default:
        fail('Usage: histories.php write <directory> <path>|registered <service> [--fixtures]|replay <service> <type>...|complete <directory>');
}
