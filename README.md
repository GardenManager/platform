# Garden Manager

A multi-tenant garden management platform for individuals and for organizations such as landscaping companies, municipalities and orchards. Users record gardens and areas, plants, suppliers and procurements, individually located plantings, care events and yields.

The platform is a set of Symfony microservices in this repository. Every module exposes a REST API and a web user interface.

## Status

Early platform work. The repository contains the conventions, the verified version matrix, the directory layout and the Makefile-driven Compose stack; there is no application code yet. The epic *Platform Base & Developer Experience* (`GM-1`) is in progress.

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

Everything runs in Docker, driven by the Makefile at the repository root. Nothing else is installed on the host.

### Prerequisites

- Docker Engine with the Compose plugin (`docker compose`), Make and Git. The versions the setup was verified with are in [docs/versions.md](docs/versions.md).
- A working copy on a local disk. Do not keep it on a network share: bind mounts and file watching are unreliable over SMB.

### Quick start

```bash
git clone https://github.com/GardenManager/platform.git garden-manager
cd garden-manager
make up      # creates .env from .env.dist on first use, then starts the core profile
make ps      # shows the running containers
make down    # stops them again
```

At this stage the `core` profile holds only the build-only FrankenPHP base images, so `make up` starts no container, but its first run builds them, which takes about two minutes and needs network access. A placeholder container stands in for the other profiles (`make up profiles=events`). The services and the infrastructure arrive with the following stories of `GM-1`.

### Makefile targets

`make help` prints the current list.

| Target | What it does |
|---|---|
| `make help` | List the available targets |
| `make up` | Start the stack in the background and wait until it runs |
| `make down` | Stop and remove the containers of every profile; volumes are kept |
| `make reset` | Remove the containers and volumes of every profile; all local data is lost |
| `make ps` | Show the containers of the stack |
| `make logs` | Follow the logs of every service, or of one with `service=<name>`; `follow=0` prints and exits, `tail=<n>` sets how many lines of history are shown |
| `make sh service=<name>` | Open a shell in a running container |
| `make build` | Build the images of every service, or of one with `service=<name>`; this includes the FrankenPHP base images |
| `make test-images` | Build the FrankenPHP base images and check them from the inside: required PHP extensions, the dev and prod setup, requests served in worker mode |

### PHP base images

Every PHP service builds on one image from [docker/frankenphp/Dockerfile](docker/frankenphp/Dockerfile): FrankenPHP 1.14 on thread-safe PHP 8.6 with the extensions the platform needs.

| Target | Compose service | Contents |
|---|---|---|
| `dev` | `frankenphp-dev` | Xdebug (off until `XDEBUG_MODE` is set), Composer, Git, `php.ini-development`. Trusts the mkcert root CA mounted at `/usr/local/share/mkcert/rootCA.pem` |
| `prod` | `frankenphp-prod` | No development tooling and no compiler, `php.ini-production`, OPcache without timestamp checks. Runs as user `app` (uid 10001) without capabilities |

Both serve plain HTTP on port 8080; TLS terminates in front of them. The two services exist only to be built (`scale: 0`), so `make up` never starts them. The extension versions, and why some of them are pinned or patched, are in [docs/versions.md](docs/versions.md).

### Compose profiles

`compose.yaml` splits the stack into profiles so that only what is needed runs.

| Profile | Contains |
|---|---|
| `core` | Traefik, the application services, PostgreSQL, Valkey, Authentik, Mailpit |
| `events` | Kafka, outbox relays and consumers |
| `authz` | OpenFGA |
| `temporal` | Temporal, its UI and the workers |
| `obs` | OpenTelemetry Collector, VictoriaMetrics, VictoriaLogs, VictoriaTraces, Grafana |

`make up` starts the profiles listed in `COMPOSE_PROFILES` in `.env`, which is `core` by default. Pass a list to start a different set once:

```bash
make up profiles="core events obs"
```

`make down`, `make reset`, `make ps`, `make logs`, `make sh` and `make build` always act on every profile.

### Configuration

`.env.dist` holds every variable Docker Compose reads, with its default. The Makefile copies it to `.env` on first use; `.env` is git-ignored and is the place for local changes. An existing `.env` is never overwritten, so a variable added to `.env.dist` later has to be copied over by hand.

### Repository layout

```
apps/        web/ identity/ audit/ notification/
packages/    platform-*   technical shared code only, no domain types
contracts/   events/ openapi/ authz/ temporal/
docker/      images and local infrastructure configuration
deploy/      charts/ argocd/ environments/
tests/       e2e/ isolation/ conformance/
docs/        versions.md conventions/ runbooks/
```
