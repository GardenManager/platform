# Garden Manager

A multi-tenant garden management platform for individuals and for organizations such as landscaping companies, municipalities and orchards. Users record gardens and areas, plants, suppliers and procurements, individually located plantings, care events and yields.

The platform is a set of Symfony microservices in this repository. Every module exposes a REST API and a web user interface.

## Status

Project kickoff. The repository contains conventions and the verified version matrix; there is no application code yet. Work starts with the epic *Platform Base & Developer Experience* (`GM-1`).

## Where things are

| What | Where |
|---|---|
| Work items | Jira project `GM`: https://irrigation-controller.atlassian.net/jira/software/projects/GM/boards/2 |
| Product, architecture, decisions | Confluence space `GM`: https://irrigation-controller.atlassian.net/wiki/spaces/GM |
| Conventions for contributors and agents | [CLAUDE.md](CLAUDE.md) |
| Verified versions of the stack | [docs/versions.md](docs/versions.md) |

## Architecture in one paragraph

A browser talks only to `web`, a Symfony UX application that signs the user in through a generic OpenID Connect provider and calls the service APIs with the user's token. Services own their PostgreSQL databases and isolate tenants with row-level security. They publish what happened to Kafka through a transactional outbox, and use Temporal for multi-step processes that need compensation. OpenFGA answers authorization questions. OpenTelemetry carries one trace through all of it.

Phase 1 delivers the platform and the first module, Identity & Tenancy, with four services: `web`, `identity`, `audit` and `notification`.

## Development

Everything will run in Docker, driven by a Makefile, with nothing installed on the host. The setup is delivered by `GM-1`; until then there is nothing to run.
