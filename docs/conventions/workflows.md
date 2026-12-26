# Workflows

A process of several steps that spans services or stores is a Temporal workflow. The first is `tenant-provisioning` of
`identity`, which turns a created tenant into an active one: [Undo what a failed run did](#undo-what-a-failed-run-did)
shows it. `tenant-suspension` and `tenant-resumption` show
[a workflow that nothing undoes](#a-workflow-that-nothing-undoes), and `tenant-deletion` one with
[a point of no return](#a-point-of-no-return) that also works in another service. [Temporal workers](../versions.md#temporal-workers)
lists the versions, the measurements and the known incompatibilities.

## The parts

- The `temporal` profile runs the server (`temporal:7233`, inside the Docker network only) on a PostgreSQL of its own,
  the UI at `https://temporal.gm.localtest.me` through Traefik, and one worker per service that has workflows.
  It is a default profile, because without it no new tenant becomes active; `docker compose --profile temporal up` starts
  it alone. The
  namespace is `garden-manager` and keeps a closed workflow for 7 days.
- A worker is the code of its service on RoadRunner in place of FrankenPHP: `apps/<name>/.rr.yaml` starts
  `public/index.php` with the runtime of `vanta/temporal-bundle`. One process runs the workflows and `num_workers`
  processes the activities, each with a kernel that boots once. The task queue is the name of the service.
- Its image is the target `worker` of the Dockerfile of the service, `prod` with the files of the base image
  `frankenphp-worker`: RoadRunner and ext-grpc. No other image has ext-grpc, so code that uses the client of the SDK
  (`WorkflowClient`) runs in a container of a worker image only.
- The starter, `<name>-starter`, starts the workflows that the commands of the service ask for. It is the console command
  `workflows:start-pending` of `platform-temporal` in the image of the worker, the only process that calls Temporal.
  Without `core` it logs once that it has no database and waits.

## Start a workflow

A command handler asks for a workflow, and nothing else starts one:

```php
use GardenManager\Platform\Temporal\Start\WorkflowStarts;

$this->workflows->enqueue($tenantId, 'tenant-provisioning', 'tenant-provisioning/' . $tenantId, $tenantId, $principalId);
```

The arguments are the tenant, the workflow type, the workflow id and the arguments of the workflow method. The call writes
a row of `workflow_start` in the transaction of the command, so a command that fails leaves no workflow. The starter reads
the row once it is committed and removes it once Temporal confirmed the start. A service that runs workflows and starts
none by command does not need the table.

- **The id names one run.** It is the type, a slash and the ids that say which run it is, the same for the same run. A
  workflow id runs once: the starter starts it with the reuse policy `REJECT_DUPLICATE`, and the answer that the id
  runs or has run counts as started. So a repeated start, or one that comes again because its starter died, does
  nothing. A process that may happen again for one aggregate names the occasion too, such as
  `tenant-suspension/{tenantId}/{run}` with the id of the run that the tenant keeps; without it the second occasion would
  silently not run.
- **After the retention.** The namespace forgets a closed workflow after 7 days, and its id could then start again. A
  row lives that long only when Temporal or the starter is away for days, or when a backup of the database is restored.
  So the first activity of a workflow reads the state of its aggregate and does nothing when the work is done.
- **Ids only.** The input takes ULIDs and principal ids and nothing else, and the workflow method gets each in order, as
  the `Ulid` or `UuidV5` that it declares. The id takes letters, digits, hyphens and slashes. Temporal keeps both in clear text.
- **The tenant.** Inside a tenant only a workflow of that tenant starts. A command outside every tenant, such as one that
  creates the tenant, names it. The table has the row-level security of a tenant table and the policy
  `workflow_start_creation`, `FOR INSERT` outside every tenant; the `app` role may insert and read, and only the
  `system` role of the starter changes or deletes a row.
- **No order.** Two starts have no order between them, and none towards the events of the same command, which another
  process publishes.
- **Temporal away.** Every start waits, and the starter tries one of them every second, each in turn. The events of the service
  go on, because the relay is another process and reads another table.
- **Temporal refuses a start,** or answers others but not this one. That start waits alone, at least 1 s after the first refusal and twice as long after each further
  one, up to 60 s, for as long as it takes; the row keeps the number of refusals and the last gRPC status. The others
  start meanwhile.
- **Alerts.** `WorkflowStartLagHigh` and `WorkflowStarterMissing`, which [Workflow starts](../runbooks/workflow-starts.md)
  handles.

`make stan` fails for code outside `platform-temporal` that uses the client of the SDK (`Temporal\Client`) or the starter,
in a controller, a command handler or anywhere else but tests (`phpat.testOnlyTheStarterCallsTemporal`).
`make test-workflow-start` checks the starter of `identity` against PostgreSQL, Kafka and Temporal.

## Add a workflow or an activity

Workflows and activities belong to `Infrastructure` of their module, as the handlers of events do. An activity
translates its input into a command or a query on the bus, with the principal of its service, and does nothing else.

- A workflow is a class with `#[WorkflowInterface]` and one method with `#[WorkflowMethod(name: '…')]`; an activity a
  class with `#[ActivityInterface(prefix: '…')]` and methods with `#[ActivityMethod(name: '…')]`. Service discovery
  registers both on the worker of the service; no configuration names them.
- An activity returns a value, such as the id it worked on: PHPStan refuses the `yield` of a `void` one.
- An activity is a service with constructor injection. A workflow is not: Temporal creates it, and the bundle removes it
  from the container. It takes no service, reads no clock, no random value and no database, and calls activities
  through `Workflow::newActivityStub()`, whose results it takes with `yield`.
- A workflow that keeps state in properties, such as for a query, carries `#[WorkerState(reason: '…')]`: the rule of
  `make stan` takes it for a service.
- Name both explicitly. The name is in the history of every running workflow, so renaming one breaks them.
- Run an activity through `TenantStep` and give it the options of `Steps`, both of `platform-temporal`, as
  [Repeated attempts](#repeated-attempts) and [Retries](#retries) describe. An activity without them needs a start-to-close
  timeout and a retry policy of its own, and has to bear a second run by itself.
- Its command locks the aggregate, does only what is missing and refuses an aggregate that has left the state the
  workflow works in: another run of the process may have left something behind, which no record of this run tells.
- Declare every input and result with a type of [What the history may hold](#what-the-history-may-hold).
- Record the runs of a new workflow, those that fail included, as [Recorded histories](#recorded-histories) describes:
  `make test-workflow-replay` fails without them.
- A change of a workflow follows [Change a workflow](#change-a-workflow).

[Infrastructure/Workflow](../../apps/identity/src/Tenancy/Infrastructure/Workflow) of the module `Tenancy` of `identity`
is the example.

## What the history may hold

Temporal keeps the inputs and results of workflows, activities, signals, queries and updates in clear text, and shows them
in its UI. So they are ids and never a name, an address or a token. These types are allowed:

- `Ulid`, and `UuidV5` for a principal id;
- backed enums, `int`, `bool` and `DateTimeImmutable`, which loses its fractions of a second;
- each of them nullable, and `void` for a signal;
- a class with the attribute `#[WorkflowPayload]` of `platform-temporal`, for more than single arguments can say. It is
  `final readonly` with properties of the types above, and has no parent and no method but its constructor, because the
  serializer writes what a getter returns too.

`make stan` refuses everything else (`workflowPayload.type`, `workflowPayload.class`), a `string` and an array included,
tests aside, and a handler that a workflow registers at runtime, such as with `Workflow::registerSignal()`
(`workflowPayload.handler`). It looks at the methods with `#[WorkflowMethod]`, `#[SignalMethod]`, `#[QueryMethod]`, `#[UpdateMethod]` and
`#[ActivityMethod]`, at every public method of an `#[ActivityInterface]` or `#[LocalActivityInterface]`, at their
implementations and at the marked classes. A workflow method
names its result as the fourth type of its generator, `Generator<mixed, mixed, mixed, bool>`, and with
`#[ReturnType]`.

A workflow takes no service, so it knows only what these types let in, and what it hands on is ids too. The rule does not
see what code writes past them: the details of a heartbeat, a memo, a search attribute, the result of
`Workflow::sideEffect()`, and a handler registered through a callable such as `Workflow::registerSignal(...)`. Put ids only
there as well.

The history keeps the name of the class with each payload that is an object, and the reader instantiates that class. So a
`#[WorkflowPayload]` or an enum is not renamed or moved while a history names it, and an activity on the worker of another
service cannot read one that it does not have: give that activity single arguments.

A failure is in the history as well, with its message, its causes and its stack trace. `ActivityFailureInterceptor`, which
`PlatformTemporalBundle` adds to the worker, replaces every exception of an activity, one of an input that it cannot
read included, by one that names the activity and the class of the exception only. The log line of the worker has
everything. A cancelled activity stays cancelled. The SDK creates the service of the activity before the interceptor runs:
an exception of its constructor, or of one of its dependencies, would reach the history as it is, so a constructor does no
work.

## Repeated attempts

Temporal hands out an activity again when it got no answer: the worker died after the commit, or the attempt took longer
than its timeout and may still be at work. `TenantStep::run()` makes the second attempt harmless:

```php
return $this->step->run($tenantId, $founderId, function () use ($tenantId, $run): Ulid {
    $this->commands->dispatch(new ActivateTenantCommand(Principal::service('identity'), $tenantId, $run));

    return $tenantId;
});
```

It runs the work as one transaction inside the tenant, whose events name the user the workflow works for in `onbehalfof`,
and records the result in the table `activity_execution` in the same transaction. Another attempt finds the record,
returns its result and does nothing.

- **The key** is the run id of the workflow and the id of the activity in that run. Every attempt of Temporal has the same
  one. A call that the workflow makes again, such as the next one of `Steps::attempt()`, has another, and so has every
  activity of another run of the same workflow id, whose activity ids start again.
- **A failed attempt** leaves no record, because its transaction rolled back.
- **Two attempts at once** wait for each other with an advisory lock: the second gets the result of the first once that
  committed, and fails with `StepUnavailable` after 5 s, so Temporal tries it again.
- **Another store,** such as OpenFGA, is not part of the transaction. Its write runs before the commit and is one that may
  run twice, as `TupleStore` writes and deletes: when the commit fails, the next attempt writes it again. Never write it
  with `TenantTransaction::afterCommit()` in an activity: an attempt that finds the record would not repeat a write that
  was lost after the commit.
- **Everything goes inside** the closure. Code outside it runs with every attempt, and a second `run()` in one activity
  fails, since the activity is in its tenant already.
- **The records** are kept for 30 days (`platform_temporal.execution_retention`), long after Temporal stops asking, unless
  a worker is away for that long; then the state of the aggregate protects the work. `activities:purge` deletes them as the
  `system` role; in `identity` the container `identity-idempotency-purge` runs it every hour.

The table is a tenant table. The `app` role may insert and read, and the result is in it as the history has it.

## Retries

`ActivityFailureInterceptor` sorts a failure of an activity as the consumers of events do:

| Failure | In the history | What happens |
|---|---|---|
| Transient: a lost database connection, a deadlock, an exception marked with `TransientFailure`, such as an OpenFGA that does not answer | `StepUnavailable` | Temporal tries again for as long as it takes, 1 s to 60 s apart |
| Any other | `StepFailed` | `Steps::attempt()` in the workflow tries it 5 times, waiting 1, 2, 4 and 8 s in between, and then throws |

`Steps::options()` declares `StepFailed` as not retryable for Temporal, so that the workflow counts these failures alone:
the attempt number of Temporal would count those of an outage too, and the first other failure after it would be the last.
Neither exception has a cause or a message of its own beyond the names of the step and of the exception, because the
message of a database holds the values of a row.

## Undo what a failed run did

A run that cannot finish undoes its steps in reverse order and leaves a state that an operator sees. `Saga` of the SDK
keeps the compensations:

```php
$saga->addCompensation(static fn() => $undo->revokeAccess($tenantId, $founderId, $run));
yield from Steps::attempt(static fn() => $steps->grantAccess($tenantId, $founderId, $run));
```

- Register the compensation before its step: a step may do its work and fail all the same.
- A compensation gets `Steps::compensationOptions()`: it is tried until it succeeds, whatever its failure.
- Catch `TemporalFailure`, which a cancelled run throws too, yield `$saga->compensate()`, which a cancellation does not
  stop, and throw the failure again, so that the run shows as failed.
- A compensation does nothing for an aggregate that the workflow finished, such as an active tenant, or that another run
  works on by now: an attempt whose answer was lost comes again after its timeout, and an operator may have started the
  next run meanwhile. So the aggregate keeps the id of its run, an input of every activity, and refuses any other run.
- The last compensation sets the final state under the lock of the aggregate and also removes what an attempt that timed
  out wrote after its own compensation ran. From then on such an attempt finds the state or another run and refuses.
- Another process that writes the same data, such as a projector or a reconcile, leaves the aggregate alone while the
  workflow works on it, and takes the final state into account.
- Facts for other services go out with the step that makes them true for good. A failed `tenant-provisioning` emits none.

The steps of `tenant-provisioning`: `create-owner`, `grant-access`, `create-default-roles`, `grant-access` again for the
roles, and `activate`, which emits the events of the tenant, its membership and its roles. The first one answers `false`
when the run does not provision the tenant, and the run ends. [Tenant provisioning](../runbooks/tenant-provisioning.md) is
its runbook and `make test-tenant-provisioning` its check.

## A workflow that nothing undoes

Where a half-done process is worse than one that waits, undoing it is no answer: a suspension that gave up would leave
people access. The command makes the change that counts in its own transaction, such as the status that refuses every
request, and the workflow finishes what follows from it.

- Its activities get `Steps::persistentOptions()` and are called without `Steps::attempt()`: each is tried until it
  succeeds, whatever its failure, 1 s to 60 s apart. The run stays open meanwhile, which the Temporal UI shows.
- The aggregate keeps the id of the run and when it began and ended (`workflow_run`, `run_started_at` and `run_ended_at` of
  `tenant`). The last step ends it. So the rows tell which runs are still at work, also one that was terminated or lost,
  and a gauge that a `ReportedMetrics` reports from them alerts the operators.
- The opposite command replaces the run rather than waiting for it: it writes its own run into the aggregate, and every
  step of the earlier one answers `false` from then on, which ends that workflow without an event.
- The same command again does nothing once its run ended, and starts another run in its place while it did not. That is
  the way out for a run that was lost, and it needs no console command.
- A cancelled or terminated run leaves the aggregate as it is, with its run open.

`tenant-suspension` has the steps `delete-access`, which deletes every tuple of the tenant, its roles and its groups, and
`end`, which ends the run and emits `identity.tenant.suspended.v1`; `tenant-resumption` has `restore-access` and `end`. The
rows stay, so every process that writes the tuples from them has to know the status: `TenantStatus::grantsAccess()` tells
the projector, the reconcile and a grant after a commit. [Tenant lifecycle](../runbooks/tenant-lifecycle.md) is their
runbook and `make test-tenant-lifecycle` their check.

## A point of no return

A workflow that destroys data can be undone only until the first of it goes. `tenant-deletion` of `identity` has both halves:

| Step | Task queue | What it does | When it fails for good, or the run is cancelled |
|---|---|---|---|
| `delete-access` | `identity` | Deletes every tuple of the tenant, its roles and its groups | `cancel` gives the tenant its earlier status and access back, and the run fails |
| `remove-data`, repeated | `identity` | Passes the point of no return, then removes up to 200 rows in one transaction, until none is left | The same for the first one that did not commit; from then on tried until it succeeds, as every step below |
| `audit-log.close` | `audit` | Records the tenant as deleted, so that the operator of the cell can read its log | |
| `remove-tenant` | `identity` | Removes the row and emits `identity.tenant.deleted.v1` | |
| `remove-organization` | `identity` | Removes a personal organization that has no other tenant, and emits `identity.organization.deleted.v1` | |

- The aggregate knows on which side it is, not the workflow: `deleting_from` of `tenant` holds the status to go back to, and
  the transaction that removes the first rows clears it. So a compensation that comes late, or a second run that a repeated
  request started, asks the row and never gives back a tenant without its data. `cancel` answers `false` then, and the run
  goes on.
- `cancel` also finishes what the deletion interrupted: when it replaced a run that was still suspending or resuming the
  tenant, it starts another run of that kind, or the tenant would keep the status without its access or its event.
- What follows the first `remove-data` runs in `Workflow::asyncDetached()`, which a cancellation does not reach. Its
  activities get `Steps::persistentOptions()`.
- A step that removes much does it in batches, each an activity of its own, so that no transaction and no attempt grows with
  the tenant. The number of batches is in the history, and the workflow holds nothing of them but whether one was the last.
- A step that works after its tenant is gone runs in `CellStep` of `platform-temporal`, a transaction outside every tenant.
  `ExecutionRecords` cannot record it, since a record belongs to a tenant, so its work has to find in its own rows that it is
  done.
- Rows that the `app` role may not delete, or that the last steps write themselves, are left to a purge:
  `identity:tenants:purge`.

### An activity of another service

A workflow calls another service through an activity on the task queue of that service, never through its API or its
database. The calling service declares an interface with the names and the types only, `AuditLogClosing` of `identity`, and
the stub gets `->withTaskQueue('audit')`; the other service implements the activity under the same names, `AuditLogSteps` of
`audit`, and dispatches a command of its own. The two share no code: the names, the order of the arguments and their types
are the contract, which the recorded histories and `make test-tenant-lifecycle` check. A worker with activities only needs no
`WorkflowStarts` and no starter.

## The trace of a workflow

The creation of a tenant is one trace, from the request of `web` to the last write of its workflow:

```
POST tenancy_tenant_create                     web
└ POST …/organizations/{organizationId}/tenants    identity
  ├ start tenant-provisioning                  identity-starter, one span for each attempt
  └ workflow tenant-provisioning               identity-worker, one span for the run
    ├ run tenant-provisioning.create-owner     one span for each attempt, with its statements, commands and calls below it
    ├ run tenant-provisioning.grant-access
    └ …
```

The row of a start holds the `traceparent` of its command and its tenant. The starter puts both into the header of the
workflow (`_tracer-data`, as the OpenTelemetry interceptors of the Temporal SDKs do, and `tenant-id`), and the SDK passes
the header on to the activities, the child workflows and the run that continues the workflow. `PlatformTemporalBundle`
adds the rest to the worker, so a workflow and an activity need no code for it:

- **The run** is one span, `workflow <type>`, from its first task to its end. The code of a workflow runs again from the
  start when another process takes the run up, so `WorkflowTraceInterceptor` makes the span when the run ends, and never
  in a replay. A run whose end Temporal did not take, as when a signal arrived with it, ends again and may leave a second
  span with the same id, and count twice. The id is computed from the run id, so the activities name it as their parent
  before it exists. Until the run ends, the trace shows its activities without their parent, and a run that is terminated
  or times out never gets its span, because its code does not run then. Nor does one whose worker dies between the answer
  that ends the run and the export, which also misses in `workflow.runs`.
- **An attempt of an activity** is a span `run <activity type>`. Its statements, its calls of OpenFGA and its commands are
  below it, so the commands can write to the outbox and to the audit log in the trace of the request. The attempts that
  Temporal repeats have the same `temporal.activity.id` and a growing `temporal.activity.attempt`; `Steps::attempt()`
  calls a new activity after a `StepFailed`, which has another id and begins at 1 again. An attempt whose process dies leaves
  no span; the next one shows by its number that it was not the first. A failed attempt names `StepFailed` or
  `StepUnavailable`, and the log line of the failure the exception behind it.
- **Attributes**: `temporal.workflow.type`, `temporal.workflow.id`, `temporal.workflow.run_id`, `tenant_id`, for an activity
  `temporal.activity.type`, `temporal.activity.id` and `temporal.activity.attempt`, and for a run its `outcome`:
  `completed`, `failed`, `cancelled` or `continued`. They hold ids and names of the code only.
- **Log lines** of an activity carry its trace and span and the tenant it entered, those of a workflow
  (`Workflow::getLogger()`) the span of the run and the tenant of its start. The logger writes nothing in a replay.
- **Exceptions** leave their class in a span and nothing else, in every service, because a message may hold the values of a
  row. The log line of the failure, which names the same trace, has the rest.

A workflow that was started by hand, such as with the CLI, has no span of its own, and each of its activities begins a
trace.

Changing a span, an attribute or the header changes no command of a workflow, so recorded histories go on to replay.

### Metrics and the export

The worker counts `workflow.runs` by `temporal.workflow.type` and `outcome`, and `workflow.activity.attempts` by
`temporal.workflow.type`, `temporal.activity.type` and `outcome`: `completed`, `unavailable` for a `StepUnavailable`,
`cancelled` for an attempt that its heartbeat ended, else `failed`. Its processes send deltas of one series (`OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE=delta` and
`OTEL_PHP_DETECTORS=none`), which the Collector adds up; [Observability](../versions.md#metrics-of-request-workers) has
the query of such a counter.

`TracedWorkerFactory` exports the telemetry of a process at the end of each task, once RoadRunner has the answer, and the
`OTEL_BSP_*` and `OTEL_BLRP_*` settings of the worker keep the SDK from exporting within one. After an export that failed
the process exports nothing for 30 s, so that a Collector that is away costs one attempt of about half a second in that time, not one for
each task; what it records meanwhile waits in the queues of the SDK.

A service whose aggregates wait for a workflow reports that from its rows, not from the worker, which may be down: a
service that implements `ReportedMetrics` of `platform-temporal` is asked by the starter whenever it exports its own
metrics. `ProvisioningMetrics` of `identity` reports `tenant.provisioning.age` and `tenant.provisioning.failed`, which
`TenantProvisioningSlow` and `TenantProvisioningFailed` watch.

## Between two activities

After every activity, one that failed included, the bundle calls `services_resetter`, as FrankenPHP does after a
request: the tenant context empties, the entity manager clears, and a transaction left open is rolled back with a
warning. An activity therefore starts outside every tenant and transaction. It enters its tenant with
`TenantContext::enter()` and works in `TenantTransaction::run()`; the tenant connection refuses a statement outside.

The database connection stays open from one activity to the next. When the server closed it meanwhile, the first
activity to use it fails, and the next one, or the next attempt, connects again: a retry policy with one attempt turns
a restart of PostgreSQL into a failed workflow.

Nothing is reset after a workflow task. Workflow code uses no service, so nothing needs to be.

The Doctrine integration of the bundle, `vanta/temporal-doctrine`, is not installed: it pings the connection outside a
transaction, which the tenant connection refuses.

`ActivityWorkerTest` of `identity` shows the tenant, the transaction and the connection between two activities, without
RoadRunner or Temporal: `ActivityTasks` hands the worker its tasks.

## Add a worker to a service

1. `composer require temporal/sdk vanta/temporal-bundle`, `TemporalBundle` in `config/bundles.php`, and
   `config/packages/temporal.yaml` and `.rr.yaml` as in `identity`, with the name of the service as the task queue.
2. The targets `worker-dev` and `worker` in the Dockerfile, as in `apps/identity/Dockerfile`.
3. `<name>-worker` in the `compose.yaml` of the service, as `identity-worker`.
4. `composer require garden-manager/platform-temporal`, `PlatformTemporalBundle` in `config/bundles.php` after
   `PlatformMessagingBundle`, `config/packages/platform_temporal.yaml` with the task queue and the starter, and
   `TEMPORAL_ADDRESS` and `TEMPORAL_NAMESPACE` in `.env`, as in `identity`.
5. The migration of `activity_execution` as in `identity`, the table in the `schema_filter` of `doctrine.yaml`, and
   `activities:purge` every hour in a container with `DATABASE_SYSTEM_URL`, as in `identity-idempotency-purge`.
6. When its commands start workflows, the migration of `workflow_start` and `<name>-starter` in the `compose.yaml`, as in
   `identity`, and the table in the `schema_filter` of `doctrine.yaml`. `audit` has activities only and none of these.
7. The image of the worker in `make build` of the jobs `test-temporal`, `test-workflow-replay` and `cache` of CI, and the
   worker in the running services that `tests/temporal/check.sh` expects.

## Reload the code

In development `docker/temporal/worker.sh` watches the directories it is given and starts RoadRunner again when a PHP or
YAML file changes, which takes a few seconds; the activities in progress finish first. A worker with broken code stops
and starts again with the next change. A running workflow continues on the new code, so a change of a workflow that is
not deterministic for its history blocks it, visible as a failed workflow task in the UI, until the code fits again.

## Recorded histories

Temporal rebuilds the state of a running workflow by replaying its history against the current code. A change that makes the
code give other commands than the history has blocks every run that started before it. `make test-workflow-replay` finds
such a change before the merge: it replays every history of `contracts/temporal` with the replayer of the SDK and fails
with the names of the workflow and the file.

A history is `contracts/temporal/<service>/<workflow type>/<path>.json`, where the service is the task queue. The paths
of `tenant-provisioning`:

| File | The run |
|---|---|
| `completed.json` | Every step at the first attempt |
| `failed.json` | A step that fails for good: the five attempts of `Steps::attempt()` with their timers, then the compensation |
| `retried.json` | A step whose transient failures Temporal repeated until it succeeded |
| `cancelled.json` | A run cancelled at work, and undone |

Those of `tenant-suspension` and `tenant-resumption` are `completed.json` and `replaced.json`, a run whose tenant another run
took over, and `retried.json` of the suspension. Those of `tenant-deletion` are `completed.json`, `failed.json`, a run that was
undone before the point of no return, `cancelled.json`, one that was cancelled right before it, `retried.json`, whose step in `audit` failed first and which was cancelled meanwhile,
and `replaced.json`.

The check requires a history of every workflow type that a worker registers, and every registered activity type in at
least one history, of a workflow of whichever service. So a compensation needs a history of a run that failed, and a
worker with activities only needs none of its own. The workflows and activities of `tests/` are exempt: no run of theirs
outlives a deployment. The paths beyond that are up to the author: a history protects only the code that its run went
through. A timer before `activate` breaks `completed.json` and replays `failed.json`, which never gets there.

### Record a history

```bash
make record-history workflow=<workflow id> name=<path>
```

It takes a closed run from the running local stack and writes the file; the service and the type are in the history. It
removes the identities of the workers, the stack traces and the other traces of the machine, and refuses an open or
terminated run and any text, number or field that it does not know, because the repository is public. The check refuses
such a file too. In a payload it takes an enum value in lowercase words with hyphens or underscores only, and a number below
1,000,000, since a larger one may be a telephone number. A field of a new kind of event is added to `FIELDS` of
`tests/workflow-replay/histories.php` with the form of its value.
`make test-tenant-provisioning histories=write` records all four paths of `tenant-provisioning` again, once the check
passed, and `make test-tenant-lifecycle histories=write` those of the suspension, the resumption and the deletion. The check of another
workflow does the same with `tools/record-history <workflow id> <path> [<directory>]`.

The check runs RoadRunner in the worker image of each service with a `.rr.yaml`. RoadRunner starts only when it reaches a
Temporal server, so a development server of the CLI (`temporal server start-dev`) runs beside it, which keeps nothing.
To replay a run of the local stack without recording it:

```bash
docker compose --profile temporal run --rm temporal-cli workflow show --workflow-id <id> --output json > apps/identity/var/history.json
```

```bash
docker compose --profile temporal exec identity-worker php bin/console temporal:workflow:replay <workflow type> --history-file=var/history.json
```

## Change a workflow

**Until the first deployment** no run has to survive a change. Change the workflow in place, without a version, and
record its histories again in the same pull request. A red check then only says that the change does not replay.

**From the first deployment on** a recorded history stays, and a change must replay it.

| Change | Replays |
|---|---|
| Another order of activities, one more or less, or another name of one | No |
| A timer, a child workflow or a signal to another workflow added or removed | No |
| Another number of attempts in `Steps::attempt()`, for every workflow that uses it | No |
| A condition that leads to other commands | No |
| The length of a timer, the timeout or the retry policy of an activity | Yes |
| The input of an activity, or the result of the workflow | Yes |
| The code of an activity, a span, a log line, a header | Yes |

The replayer compares the kind, the order and the names of the commands and nothing else. So a green check does not say
that a change is right for an open run: one that hands an activity its ids in another order replays, and the run takes
the new code from its next task on. For a change that replays, decide by reading whether an open run may take it half
way.

### A version or a new type

Put a change that does not replay behind a version:

```php
$version = yield Workflow::getVersion('roles-first', Workflow::DEFAULT_VERSION, 1);
// the steps before the change
if (Workflow::DEFAULT_VERSION === $version) {
    // the steps as they were
} else {
    // the steps from now on
}
```

Read the version in the first line of the workflow, however late the change comes. Then every run that starts from now on
has the version in its history as a marker from its first task on, and every run without the marker takes the old branch,
also one that an operator resets later. The id of the change, `roles-first`, is unique in the workflow and never used again.
Leave the recorded histories as they are, and record the new branch under names of its own, such as
`completed-roles-first.json`. The SDK for PHP has no `patched()`.

Take a new workflow type, such as `tenant-provisioning-v2`, instead when

- the input or the result changes, which a version cannot tell apart, since the input is read before any code runs;
- the change touches most steps or their compensations, so that the branches would hold two workflows;
- a second or third version in one workflow makes its paths hard to follow.

The commands then start the new type. The old class stays registered with its histories until it may go, as an old
branch does. Its workflow ids differ by their type, so nothing but the state of the aggregate keeps both from running
for one.

### How long an old branch stays

An old branch, or an old type, stays until in every cell

- no open run is on it. A transient failure is retried without a limit, so a run may stay open for as long as its cause
  lasts, and no time alone is enough;
- and 7 days have passed since the last such run closed, the retention of the namespace, within which an operator may still
  reset or replay it.

One query of the Temporal of the cell answers both, because the server forgets a closed run after the retention. The
old branch may go when it lists nothing:

```bash
docker compose --profile temporal run --rm temporal-cli workflow list --query "WorkflowType='<type>' AND (TemporalChangeVersion IS NULL OR TemporalChangeVersion != 'roles-first-1')"
```

Do not ask for the time of the start instead: a run that was reset starts anew and may still be on the old branch.

An old type may go when no run of it is listed (`WorkflowType='<type>'`) and no row of `workflow_start` asks for it, since
a start that waited is made after the deployment too.

### Retire an old branch

1. Remove the old branch and raise the lowest version: `yield Workflow::getVersion('roles-first', 1, 1)`. A run of the
   old branch that was overlooked then fails its workflow task with `Workflow code removed support of version`, stays open
   and goes on once the branch is back, instead of taking wrong steps.
2. In the same pull request delete the histories of the old branch, which cannot replay any more.
3. A later change may remove the call of `getVersion()` too: a history with the marker replays without it.

For an old type delete the class, its histories and the activities that only it used.

## Look at a workflow

```bash
docker compose --profile temporal run --rm temporal-cli workflow list
```

The UI shows the same with the history of each. The worker writes the JSON lines of the service and those of
RoadRunner to its standard output (`make logs service=identity-worker`). Grafana shows the trace of a run by the trace id of
any of these lines.
