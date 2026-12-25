# skeleton

A service of Garden Manager, generated from `templates/service`. [CLAUDE.md](../../CLAUDE.md) describes the layers, the
conventions and the `make` targets; `make qa service=skeleton` checks the service.

## Workflows

A process of several steps that spans services or stores is a Temporal workflow.

- [Workflows](../../docs/conventions/workflows.md) is the guide:
  [add a worker](../../docs/conventions/workflows.md#add-a-worker-to-a-service),
  [add a workflow](../../docs/conventions/workflows.md#add-a-workflow-or-an-activity) and
  [record its histories](../../docs/conventions/workflows.md#recorded-histories).
- Before you change a workflow that is deployed, read when a change needs a version, when a new workflow type is better,
  and how long the old code stays:
  [Messaging, Outbox & Sagas](https://irrigation-controller.atlassian.net/wiki/spaces/GM/pages/4390931) on Confluence,
  *Change a workflow*, with the steps in [Change a workflow](../../docs/conventions/workflows.md#change-a-workflow).
