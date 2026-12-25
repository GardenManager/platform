<?php

declare(strict_types=1);

/*
 * The client of make test-temporal, in the container of identity-worker, through ext-grpc:
 *   check.php hello <count>         runs hello workflows one after the other and prints the workers that ran them
 *   check.php retry                 an activity that fails twice succeeds at the third attempt
 *   check.php duplicate             a second start of a completed workflow id is refused
 *   check.php start <id> <seconds>  starts a hello workflow whose activity takes a while
 *   check.php result <id>           its activity ran once
 */

use GardenManager\Identity\Tests\Fixture\Workflow\Greeting;
use GardenManager\Identity\Tests\Fixture\Workflow\GreetingRequest;
use Temporal\Client\GRPC\ServiceClient;
use Temporal\Client\ClientOptions;
use Temporal\Client\WorkflowClient;
use Temporal\Client\WorkflowOptions;
use Temporal\Common\IdReusePolicy;
use Temporal\Exception\Client\WorkflowExecutionAlreadyStartedException;

require '/srv/gm/apps/identity/vendor/autoload.php';

// activities.num_workers of apps/identity/.rr.yaml
const ACTIVITY_PROCESSES = 2;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(\STDERR, 'FAIL  ' . $message . "\n");
        exit(1);
    }
}

function client(): WorkflowClient
{
    static $client = null;

    return $client ??= WorkflowClient::create(
        ServiceClient::create((string) getenv('TEMPORAL_ADDRESS')),
        new ClientOptions()->withNamespace((string) getenv('TEMPORAL_NAMESPACE')),
    );
}

function options(string $id): WorkflowOptions
{
    return WorkflowOptions::new()
        ->withTaskQueue('identity')
        ->withWorkflowId($id)
        ->withWorkflowIdReusePolicy(IdReusePolicy::RejectDuplicate)
        ->withWorkflowExecutionTimeout(120);
}

function start(string $id, GreetingRequest $request): void
{
    client()->start(client()->newUntypedWorkflowStub('hello', options($id)), $request);
}

function result(string $id): Greeting
{
    $greeting = client()->newUntypedRunningWorkflowStub($id, workflowType: 'hello')->getResult(Greeting::class, 90);
    check($greeting instanceof Greeting, 'the workflow ' . $id . ' returned no greeting');

    return $greeting;
}

[, $command, $argument, $seconds] = $argv + [1 => '', 2 => '', 3 => '0'];
$run = bin2hex(random_bytes(6));

switch ($command) {
    case 'hello':
        $activities = [];
        for ($i = 1; $i <= (int) $argument; ++$i) {
            start("hello/$run/$i", new GreetingRequest('Ada'));
            $greeting = result("hello/$run/$i");
            check('Hello, Ada!' === $greeting->greeting && 1 === $greeting->attempt, 'the greeting is ' . json_encode($greeting));
            check(1 === $greeting->sinceReset, sprintf('the services were not reset before activity %d of the worker %s', $greeting->activities, $greeting->worker));
            check($greeting->activities > ($activities[$greeting->worker] ?? 0), 'the worker ' . $greeting->worker . ' lost its count');
            $activities[$greeting->worker] = $greeting->activities;
        }
        check(count($activities) <= ACTIVITY_PROCESSES, sprintf('%d kernels ran %d activities in %d processes', count($activities), (int) $argument, ACTIVITY_PROCESSES));
        echo implode("\n", array_keys($activities)), "\n";
        break;
    case 'retry':
        start("retry/$run", new GreetingRequest('Ada', failures: 2));
        $attempt = result("retry/$run")->attempt;
        check(3 === $attempt, "the activity succeeded at attempt $attempt");
        break;
    case 'duplicate':
        start("duplicate/$run", new GreetingRequest('Ada'));
        result("duplicate/$run");
        try {
            start("duplicate/$run", new GreetingRequest('Ada'));
        } catch (WorkflowExecutionAlreadyStartedException) {
            break;
        }
        check(false, 'a completed workflow id started again');
        break;
    case 'start':
        start($argument, new GreetingRequest('Ada', seconds: (int) $seconds));
        break;
    case 'result':
        $attempt = result($argument)->attempt;
        check(1 === $attempt, "the activity of $argument ran $attempt times");
        break;
    default:
        fwrite(\STDERR, "Unknown command: $command\n");
        exit(2);
}
