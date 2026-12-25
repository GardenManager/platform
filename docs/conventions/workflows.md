# Workflows

A process of several steps that spans services, such as provisioning a tenant, is a Temporal workflow. `identity` runs
them since GM-80, so far only the hello workflow of `make test-temporal`. [Temporal workers](../versions.md#temporal-workers)
lists the versions, the measurements and the known incompatibilities.

## The parts

- The `temporal` profile runs the server (`temporal:7233`, inside the Docker network only) on a PostgreSQL of its own,
  the UI at `https://temporal.gm.localtest.me` through Traefik, and one worker per service that has workflows.
  `docker compose --profile temporal up` starts it alone; `make up profiles="core authz temporal"` with the rest. The
  namespace is `garden-manager` and keeps a closed workflow for 7 days.
- A worker is the code of its service on RoadRunner in place of FrankenPHP: `apps/<name>/.rr.yaml` starts
  `public/index.php` with the runtime of `vanta/temporal-bundle`. One process runs the workflows and `num_workers`
  processes the activities, each with a kernel that boots once. The task queue is the name of the service.
- Its image is the target `worker` of the Dockerfile of the service, `prod` with the files of the base image
  `frankenphp-worker`: RoadRunner and ext-grpc. No other image has ext-grpc, so code that uses the client of the SDK
  (`WorkflowClient`) runs in a container of a worker image only.

## Add a workflow or an activity

Workflows and activities belong to `Infrastructure` of their module, as the handlers of events do. An activity
translates its input into a command or a query on the bus, with the principal of its service, and does nothing else.

- **An activity cannot write to the outbox yet.** `OutboxEmitter`, and with it every command that emits an event or
  changes an audited entity, needs a trace context, which nothing gives an activity until GM-97. Such a command throws
  `The outbox requires a valid trace context.` at every attempt.
- A workflow is a class with `#[WorkflowInterface]` and one method with `#[WorkflowMethod(name: '…')]`; an activity a
  class with `#[ActivityInterface(prefix: '…')]` and methods with `#[ActivityMethod(name: '…')]`. Service discovery
  registers both on the worker of the service; no configuration names them.
- An activity is a service with constructor injection. A workflow is not: Temporal creates it, and the bundle removes it
  from the container. It takes no service, reads no clock, no random value and no database, and calls activities
  through `Workflow::newActivityStub()`, whose results it takes with `yield`.
- A workflow that keeps state in properties, such as for a query, carries `#[WorkerState(reason: '…')]`: the rule of
  `make stan` takes it for a service.
- Name both explicitly. The name is in the history of every running workflow, so renaming one breaks them.
- Give every activity a start-to-close timeout and a retry policy: without a limit Temporal tries again for ever.
- Inputs and results are readonly classes that Symfony Serializer writes as JSON, with
  `#[ReturnType(<class>::class)]` on the workflow method.
- The history keeps the name of the class with each such payload, and the reader instantiates that class. So a class of
  an input or a result is not renamed or moved while a history names it, and an activity on the worker of another
  service cannot read a class it does not have: pass it scalars and arrays.
- The history, the UI and the log of RoadRunner show inputs, results and the **message of every exception of an
  activity** in clear text. So none of them holds a name, an address or a token.

[tests/Fixture/Workflow](../../apps/identity/tests/Fixture/Workflow) of `identity` is a working example.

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

## Reload the code

In development `docker/temporal/worker.sh` watches the directories it is given and starts RoadRunner again when a PHP or
YAML file changes, which takes a few seconds; the activities in progress finish first. A worker with broken code stops
and starts again with the next change. A running workflow continues on the new code, so a change of a workflow that is
not deterministic for its history blocks it, visible as a failed workflow task in the UI, until the code fits again.

## Export and replay a history

```bash
docker compose --profile temporal run --rm temporal-cli workflow show --workflow-id <id> --output json > apps/identity/var/history.json
```

```bash
docker compose --profile temporal exec identity-worker php bin/console temporal:workflow:replay <workflow type> --history-file=var/history.json
```

The command exits with 1 when the code in the running worker does not replay the history. It asks RoadRunner, which
starts only when it reaches a Temporal server.

## Look at a workflow

```bash
docker compose --profile temporal run --rm temporal-cli workflow list
```

The UI shows the same with the history of each. The worker writes the JSON lines of the service and those of
RoadRunner to its standard output (`make logs service=identity-worker`). It exports no telemetry yet.
