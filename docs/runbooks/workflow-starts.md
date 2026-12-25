# Workflow starts

A command asks for a workflow by writing a row of `workflow_start` in its transaction, and the starter of the service
starts it at Temporal afterwards. This runbook finds out why a workflow has not started.
[Workflows](../conventions/workflows.md#start-a-workflow) describes the row and the starter.

In `identity` a tenant stays `provisioning` meanwhile: [Tenant provisioning](tenant-provisioning.md).

The events of the service do not depend on it: the outbox relay is another process with a table of its own.
[Stuck outbox](stuck-outbox.md) handles that one.

## Recognise it

The starter exports its gauges every 5 seconds: `workflow_start.lag`, the age in seconds of the oldest workflow that has
not started, `workflow_start.pending`, how many there are, and `workflow_start.leader`, 1 for the starter that works and
0 for its followers. vmalert evaluates the rules of
[docker/vmalert/rules/workflow.yaml](../../docker/vmalert/rules/workflow.yaml) for each service:

| Alert | Fires when | Means |
|---|---|---|
| `WorkflowStartLagHigh` | the highest `workflow_start.lag` of the service stays above 60 for 5 minutes | Temporal refuses a start, or Temporal or the database is away |
| `WorkflowStarterMissing` | for a minute no starter of the service reports `workflow_start.leader` 1, while its starters reported in the past day | No starter works: none runs, or none reaches PostgreSQL |

The log of the starter tells the cases apart. In development: `make logs service=<name>-starter follow=0 tail=50`.

| Log line | Level | What happened |
|---|---|---|
| `Temporal did not start the workflow <id>: <status>. The next attempt is in <n> s.` | error | Temporal refused this one start, or gave this one no answer (`NO_ANSWER`) while it answered others. The others start. The line has the gRPC status, the number of refusals and the exception with the text of the server |
| `The workflow starter lost its connection to Temporal.` | error | Temporal does not answer. No start is at fault: all of them wait, and the starter tries one of them every second. It logs this once |
| `The workflow starter has been without its connection to Temporal for <n> s.` | warning | Once a minute meanwhile, with the latest cause |
| `The workflow starter reached Temporal again after <n> s.` | info | Once, at the first answer |
| The same three lines with `its database` | error, warning, info | PostgreSQL does not answer; another starter may lead meanwhile |
| `The workflow <id> was started before.` | info | The id runs or has run. The start counts as done: a repeated start, or one whose starter died before it removed the row |
| `The workflow starter waits until the migrations of <name> are applied:` | none | The container waits for the database or its migrations; `make migrate service=<name>` applies them |

## Find the start

Connect to the database of the service as its `system` role, in development `make psql db=<name> role=system`:

```sql
SELECT position, workflow_id, task_queue, refusals, last_refusal, next_attempt_at, created_at
FROM workflow_start ORDER BY position;
```

A row with `refusals` 0 waits for Temporal or for the starter; one with `refusals` waits for its own next attempt.

## Causes of a refusal

| `last_refusal` | Cause | Fix |
|---|---|---|
| `NOT_FOUND` | The namespace does not exist | Create it; in development `temporal-namespace` does at every `up` of the profile `temporal` |
| `INVALID_ARGUMENT` | Temporal does not accept the request, such as an empty task queue | Fix the code or the configuration that wrote the row, `platform_temporal.task_queue` for the queue. The row itself keeps the wrong value, see below |
| `NO_ANSWER` | Temporal answered other starts, but not this one: it went away in between, or a part of it is overloaded or down | Look at the server; the start goes through once it answers |
| `PERMISSION_DENIED`, `UNAUTHENTICATED` | Temporal refuses the credentials of the starter | Fix them and restart the starter |

The starter never gives a start up: the pause doubles from 1 s to 60 s, so at most a minute after the cause is gone the
workflow starts without any action. A start that is no longer wanted, or whose row holds a wrong value, needs a change of
the row by hand as the `system` role, with the owner's approval, because the aggregate of its command waits for the
workflow. Deleting the row leaves the aggregate without its workflow.

A workflow that started and does not go on is not a matter of the starter: no worker polls its task queue, or its
activities fail. The Temporal UI shows it.
