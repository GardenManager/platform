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
// What Temporal writes as the details of an activity that was cancelled while it waited for its next attempt.
const NOT_STARTED = 'ACTIVITY_ID_NOT_STARTED';
const NAME = '[a-z][a-z0-9]*(?:[-_][a-z0-9]+)*';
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
    unset($node->identity, $node->requestId, $node->stackTrace, $node->workerVersion);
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
 * What a history holds besides ids and the names of the code, or null.
 *
 * @param bool $named whether a payload here may hold a name of the code, such as the case of an enum or a version
 */
function surplus(mixed $node, bool $named = false): ?string
{
    if (is_array($node)) {
        return array_find(array_map(static fn(mixed $value): ?string => surplus($value, $named), $node), static fn(?string $found): bool => null !== $found);
    }
    if (!$node instanceof stdClass) {
        return null;
    }
    if (isset($node->metadata, $node->data) && is_string($node->data)) {
        $data = (string) base64_decode($node->data, true);
        $value = json_decode($data, true);
        $named = $named || isset($node->metadata->{'symfony.serializer.type'});

        return JSON_ERROR_NONE === json_last_error() && (is_array($value) && ['traceparent'] === array_keys($value) || holdsIds($value, $named)) ? null : $data;
    }
    if (is_string($node->message ?? null)) {
        $message = 'PHP_SDK' === ($node->source ?? null)
            ? '/^[a-z0-9.-]+ (?:failed with|could not reach what it needs:) [A-Za-z0-9_\\\\]+\.$/D'
            : '/^[A-Za-z ]*$/D';
        if (1 !== preg_match($message, $node->message)) {
            return $node->message;
        }
    }
    if (is_string($node->workflowId ?? null) && 1 !== preg_match('~^' . NAME . '(?:/(?:' . ID . '|\d+))+$~D', $node->workflowId)) {
        return $node->workflowId;
    }
    foreach (get_object_vars($node) as $key => $value) {
        $found = surplus($value, $named || in_array($key, ['markerRecordedEventAttributes', 'upsertWorkflowSearchAttributesEventAttributes'], true));
        if (null !== $found) {
            return $found;
        }
    }

    return null;
}

function holdsIds(mixed $value, bool $named): bool
{
    return match (true) {
        is_array($value) => array_all($value, static fn(mixed $item): bool => holdsIds($item, $named)),
        is_string($value) => 1 === preg_match('/^(?:' . ID . '|' . TIME . '|' . NOT_STARTED . ($named ? '|' . NAME : '') . ')$/D', $value),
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
        $missing = [];
        foreach (explode("\n", trim((string) stream_get_contents(\STDIN))) as $line) {
            if ('' !== $line) {
                [$kind, $service, $type] = explode(' ', $line);
                $missing[$kind][$type] = $service;
            }
        }
        $workflows = $missing['workflow'] ?? [];
        $errors = [];
        foreach (glob($argument . '/*/*/*.json') ?: [] as $file) {
            [$service, $type] = array_slice(explode('/', $file), -3);
            $name = substr($file, strlen($argument) + 1);
            $history = history((string) file_get_contents($file), $name);
            assertRecordable($history, $name);
            $recorded = $history->events[0]->workflowExecutionStartedEventAttributes->workflowType->name;
            if ($recorded !== $type) {
                $errors[] = sprintf('%s is a history of the workflow %s.', $name, $recorded);
            }
            if ($service !== ($workflows[$type] ?? null)) {
                $errors[] = sprintf('%s is of a workflow that %s does not register.', $name, $service);
            }
            unset($missing['workflow'][$type]);
            foreach ($history->events as $event) {
                unset($missing['activity'][$event->activityTaskScheduledEventAttributes->activityType->name ?? '']);
            }
        }
        foreach ($missing['workflow'] ?? [] as $type => $service) {
            $errors[] = sprintf('The workflow %s of %s has no history in contracts/temporal/%2$s/%1$s.', $type, $service);
        }
        foreach ($missing['activity'] ?? [] as $type => $service) {
            $errors[] = sprintf('No history schedules the activity %s of %s.', $type, $service);
        }
        if ([] !== $errors) {
            fail(implode("\nFAIL  ", $errors) . "\n      Record a run of the local stack: make record-history workflow=<workflow id> name=<path>");
        }
        break;

    default:
        fail('Usage: histories.php write <directory> <path>|registered <service> [--fixtures]|replay <service> <type>...|complete <directory>');
}
