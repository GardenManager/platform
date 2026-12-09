# CLAUDE.md

Guidance for Claude Code and other agents working in this repository.

## Project

Garden Manager is a multi-tenant garden management platform built as Symfony microservices in a monorepo. Phase 1 delivers the platform and the Identity & Tenancy module with four services: `web`, `identity`, `audit`, `notification`.

- Work items: Jira project `GM` on `irrigation-controller.atlassian.net`
- Product, architecture and decision records: Confluence space `GM` on the same site
- Verified versions: [docs/versions.md](docs/versions.md)

Read the Confluence architecture page for an area before changing it. If a change contradicts a decision record, stop and raise it instead of working around it.

## Language

- Talk to the project owner in Hungarian.
- Everything written down is English: code, comments, commit messages, pull requests, tickets, documentation.
- No Hungarian text anywhere in the code base, including tests and fixtures.

## Stack

PHP 8.6, Symfony 8.2, API Platform 5, Doctrine ORM 3.8, PostgreSQL 19. FrankenPHP 1.14 in worker mode serves HTTP. RoadRunner 3 runs Temporal workers only. Kafka (KRaft) with a transactional outbox, Temporal for sagas, OpenFGA for authorization, OpenTelemetry to the Victoria stack. The web UI is Symfony UX (Turbo, Twig and Live Components, UX Toolkit shadcn kit, Tailwind v4, AssetMapper, no Node).

Several of these versions are newer than most examples and model knowledge. Check current upstream documentation before relying on remembered APIs, and record anything surprising in `docs/versions.md`.

## Repository layout

```
apps/        web/ identity/ audit/ notification/
packages/    platform-*   technical shared code only, no domain types
contracts/   events/ openapi/ authz/ temporal/
docker/      images and local infrastructure configuration
deploy/      charts/ argocd/ environments/
tests/       e2e/ isolation/ conformance/
docs/        versions.md conventions/ runbooks/
```

## Development environment

Everything runs in Docker through the root Makefile. Do not install anything on the host and do not run PHP, Composer or Node directly on it. The working copy lives on a local disk; do not move it to a network share.

The Makefile and Compose setup are delivered by `GM-1`. Once they exist, use `make help` to list targets, and keep this section in step with them.

## Code conventions

- Module shape inside every service: `Application/{Command,Query,View,Dto}`, `Domain`, `Infrastructure`.
- CQRS: `command.bus` (permission, then validation, then transaction) and `query.bus`. API Platform providers and processors only translate HTTP to messages.
- Fail-closed permissions: every command and query declares `#[RequiresPermission(...)]` or `#[NoPermissionRequired(reason: '...')]`. Nothing else is accepted.
- Tenant boundary: repository lookups on tenant data take the tenant as the first parameter. A method that spans tenants carries an explicit attribute with a reason.
- Every route is declared tenant-scoped or tenant-less, and carries an audit classification.
- Classes are `final`; messages are `final readonly` and carry the tenant and the acting principal.
- Identifiers are ULIDs generated in the domain. Principal ids are the one exception.
- Tests mirror `src/`. Cross-cutting rules live in architecture tests.
- Shared packages never contain domain types; Deptrac enforces it.
- Tenant-defined fields use the shared custom-attribute (EAV) mechanism, not a per-module solution.
- Row-level security, OpenFGA and Kafka are not mocked in integration tests.
- No personal data or secrets in Kafka event topics or Temporal payloads; ids only.

## User-visible text

- Nothing user-visible is hard-coded.
- Translation keys are structured identifiers such as `common.plant.name`, never the English sentence.
- Plurals and variables use ICU MessageFormat.
- English is the only translation for now.

## Git workflow

- One branch and one pull request per Jira story, named after the issue: `GM-12-outbox-emitter`.
- Conventional Commits with the issue key: `feat(identity): add tenant status machine (GM-34)`.
- **Never add a `Co-Authored-By` trailer to a commit message.**
- Code review is performed by an AI agent in a loop; the owner merges. The mechanics are defined by a story in `GM-1`.
- Pushing, creating repositories and anything else visible outside this machine needs the owner's go-ahead.

## Definition of done

- Acceptance criteria met and shown by tests.
- `make qa` passes.
- User-visible text uses translation keys.
- Documentation updated where behaviour or a convention changed.
- A spike ends with its finding written down in Confluence, a recorded decision, and a test that pins the behaviour found.
