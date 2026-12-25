# Garden Manager

A multi-tenant garden management platform for individuals and for organizations such as landscaping companies, municipalities and orchards. Users record gardens and areas, plants, suppliers and procurements, individually located plantings, care events and yields.

The platform is a set of Symfony microservices in this repository. Every module exposes a REST API and a web user interface.

## Status

Early platform work. The repository contains the conventions, the verified version matrix, the directory layout, the Makefile-driven Compose stack, the shared packages `packages/platform-cqrs` (command and query buses with fail-closed permission declarations), `packages/platform-api` (problem details, health endpoints and the core exception type) and `packages/platform-security` (principal ids), the service template behind `make new-service`, the CI workflow on GitHub Actions, and the review loop with its naming check. The web application `apps/web` signs users in through Authentik and keeps their session and tokens server-side. The epic *Platform Base & Developer Experience* (`GM-1`) is done; the other services come with the epics that build them.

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
- Ports 80 and 443 free on `127.0.0.1`.
- Optional: [mkcert](https://github.com/FiloSottile/mkcert) with `mkcert -install` run once. Without it the certificates are created in a container and the root certificate has to be trusted by hand.
- A working copy on a local disk. Do not keep it on a network share: bind mounts and file watching are unreliable over SMB.

### Quick start

```bash
git clone https://github.com/GardenManager/platform.git garden-manager
cd garden-manager
make certs   # creates the certificate of *.gm.localtest.me and says how to trust it
make doctor  # checks Docker, name resolution, ports 80 and 443, certificate trust and the profiles of .env
make up      # starts the core and authz profiles and applies the migrations and the OpenFGA model
make ps      # shows the running containers
make down    # stops them again
```

The first target that runs creates `.env` from `.env.dist`. At this stage the `core` profile runs Traefik, PostgreSQL, Valkey, Mailpit, Authentik, the web application, `identity`, `audit` and `notification`; https://app.gm.localtest.me/ sends you to Authentik to sign in, calls the login hook `POST /v1/me/session` of `identity` with your access token and then shows the name `identity` keeps for you, `https://api.gm.localtest.me/identity/v1/me` answers the user record of an access token, `https://api.gm.localtest.me/audit/health/ready` reports whether `audit`, which keeps the audit log of the tenants, reaches its database and Valkey, `https://api.gm.localtest.me/audit/v1/tenants/{tenantId}/audit-entries` lists the audit log of a tenant to an access token, `audit-partitions` keeps the monthly partitions of the audit log ahead, creates a month that went missing and drops those past the retention every hour, https://traefik.gm.localtest.me/dashboard/ shows Traefik's dashboard, https://mail.gm.localtest.me/ the mail sent in development, and https://auth.gm.localtest.me/ is Authentik, the OpenID Connect provider of development. There the admin `akadmin` signs in with `AUTHENTIK_BOOTSTRAP_PASSWORD` and the test users `alice` and `bob` with `DEV_USER_PASSWORD` from `.env`. The first `make up` also builds the FrankenPHP base images and pulls the Authentik image, which takes a few minutes and needs network access; Authentik then needs about two more minutes to set up its database. The [events profile](#kafka) adds Kafka, the topic catalog that `kafka-init` applies, Kafbat UI, the outbox relays, `audit-consumer`, which records the audit events in the audit log of `audit`, `notification-consumer`, which sends the [emails](docs/conventions/emails.md) that other services ask for, and `audit-replay`, which sends back the audit events dead-lettered for a month without a partition once the month has one; the audit log of a tenant then shows its changes at `https://app.gm.localtest.me/t/{tenant}/audit-log`, each with a link to its trace in Grafana of the `obs` profile. The `authz` profile runs [OpenFGA](#authorization), whose store and model `make up` applies first. A placeholder stands in for `temporal`. The application services arrive with the epics that build them.

### First cell operator

Follow [First cell operator](docs/runbooks/cell-bootstrap.md) for private issuance and redemption. Login alone never grants operator rights.

### Makefile targets

`make help` prints the current list.

| Target | What it does |
|---|---|
| `make help` | List the available targets |
| `make certs` | Create the wildcard certificate of `*.gm.localtest.me` and restart the running containers; `mkcert=host` or `mkcert=container` picks the mkcert to run |
| `make doctor` | Check Docker, name resolution, ports 80 and 443 and certificate trust on this machine, and that `COMPOSE_PROFILES` starts `authz` with `identity` and `audit` |
| `make up` | Refuse profiles that start `identity` or `audit` without `authz`. Install the dependencies of every app and package where needed, apply the OpenFGA store and model when `authz` is among the profiles, then start the stack in the background, wait until it runs and apply the migrations of its services; creates the certificate when it is missing |
| `make down` | Stop and remove the containers of every profile; volumes are kept |
| `make reset` | Remove the containers and volumes of every profile; all local data is lost |
| `make ps` | Show the containers of the stack |
| `make logs` | Follow the logs of every service, or of one with `service=<name>`; `follow=0` prints and exits, `tail=<n>` sets how many lines of history are shown |
| `make sh service=<name>` | Open a shell in a running container |
| `make psql` | Open psql as the superuser; `db=<database>` connects to a database as its `app` role, `role=owner` or `role=system` as another |
| `make build` | Build the images of every service, or of one with `service=<name>`; this includes the FrankenPHP base images. `target=prod` builds the prod images of the apps instead |
| `make new-service name=<name>` | Generate a service in `apps/<name>` from the template; see [Services](#services) |
| `make fga-apply` | Create the OpenFGA store unless it exists, write the model of `contracts/authz` unless it is the latest, and write the ids for the services; see [Authorization](#authorization) |
| `make fga-test` | Run the model tests of `contracts/authz` and require every relation to be pinned by them |
| `make migrate service=<name>` | Apply the migrations of a service as its `owner` role |
| `make migrate-diff service=<name>` | Generate a migration of a service from its Doctrine mapping, as SQL to rewrite with the schema API |
| `make test-images` | Build the FrankenPHP base images and check them from the inside: required PHP extensions, the dev and prod setup, requests served in worker mode |
| `make test-edge` | Check name resolution and certificate trust through Traefik, from inside a non-root container and from the host, and what `make doctor` reports for names that do not resolve, for broken certificates and for `COMPOSE_PROFILES` without `authz`; then that one client over the limit of Traefik gets 429 while another is served. Needs `curl` and `openssl` on the host |
| `make test-rls` | Migrate all database services on fresh PostgreSQL and check tenant policies and keys, including partitions and those the partition job of `audit` creates. Use `service=identity` to check one service |
| `make topics` | Apply [the topic catalog](contracts/events/topics.csv) to the running Kafka broker; `catalog=<path>` applies another catalog file. `kafka-init` applies the catalog at every start of `events` |
| `make test-temporal` | Start the `temporal` profile alone in a private Compose project and run the hello workflow of `identity-worker`, a retry, the replay of its history, a stop with an activity in progress, a reload, a restart and the prod image of the worker. The first run compiles ext-grpc, which takes several minutes |
| `make test-workflow-start` | Check in a private stack how `identity-starter` starts the workflows that commands ask for: none for a failed command, one execution for repeated starts and after a kill, the events published while Temporal is away, a refused start that waits alone. Meant to be called by CI |
| `make test-kafka` | Start the `events` profile in a private Compose project, check that `kafka-init` created the topics and restores a setting changed by hand, topic updates, refusal of partition changes, of a malformed catalog and of unknown topics, that the topics and a CLI message survive a restart, and the message in Kafbat UI. Remove the project and its volume on exit |
| `make test-authz` | Start the `authz` profile alone in a private Compose project and check the health of OpenFGA, the store and model of `make fga-apply` in the environment of `identity` and `audit`, no second store or model on a second run, a changed model, a Check of the stored model, a restart, and `make fga-test` failing for a changed relation, a relation without assertions and a part of a relation no test needs. Remove the project, its volume and image on exit |
| `make test-relay` | Run the unit tests of the outbox alerts, then two outbox relays against a private broker, PostgreSQL, VictoriaMetrics and vmalert: one leader and the takeover after a kill, the order of each aggregate, a late commit, an event as long as the emitter's limit, a stopped broker, the rising lag and its alert, which clears after the outbox drained although the relay was replaced, a kill between delivery and mark, SIGTERM with deliveries outstanding, PostgreSQL stopped, and the leader alert with every relay killed. Remove the project and its volumes on exit |
| `make test-consumer` | Run the unit tests of the consumer alerts, then consumers against a private broker, PostgreSQL, VictoriaMetrics, VictoriaTraces and vmalert: each event once in its tenant and the trace of its producer, a duplicate, a retry that the later versions wait for, a write into another tenant refused, dead letters and their alert, a killed member, SIGTERM with a record in process, retries longer than `max.poll.interval.ms`, inbox pruning, the metrics, a record retried 150 times with its stall alert and its span, and the failed exports of a stopped Collector as JSON lines. Remove the project and its volumes on exit |
| `make test-identity-events` | Create an organization and a tenant as `alice` through the API, kill the relay between delivery and mark, let `identity-relay` publish the three events again and check that a consumer handles each once, in its tenant or in none and in the trace of its request. Leaves `identity` and `identity-relay` running |
| `make test-audit-consumer` | Run `audit-consumer` against a private broker, PostgreSQL and VictoriaMetrics: it waits for the migrations, each audit event becomes one entry of its tenant with the trace id of its request, a delivery again records nothing, also after the inbox forgot the event, invalid records and an event of a month without a partition are dead-lettered while later events are recorded, `audit-replay` sends an event of a missing month back once `audit-partitions` created the month, where it is recorded once, and leaves the other dead letters, a stopped PostgreSQL holds the offsets until every entry is recorded in order, and the metrics. Remove the project and its volumes on exit |
| `make test-audit-partitions` | Run `audit-partitions` against a private PostgreSQL, VictoriaMetrics and vmalert: it waits for the migrations, creates the partitions of the months ahead with a record and a log line each, reports their reach, and the alert of a missing next month fires after a dry run and clears after the next run. Remove the project and its volumes on exit |
| `make test-events` | Validate [event contracts](docs/conventions/events.md), examples and AsyncAPI, run the tests of the checker and the messaging tests, PostgreSQL started first, and check against `base=<revision>` (default merge base with `origin/main`) that the schemas stay compatible, every topic stays and every event version stays on its topic |
| `make test-kafka-client` | Compare direct rdkafka with Koco on a private broker. Check failed delivery, a mid-batch kill, in-place retry, trace headers, SIGTERM and group offsets after restart. Manual only |
| `make bench-authz` | Measure p50, p95 and p99 of Check and BatchCheck of `platform-authz` from a FrankenPHP worker against OpenFGA with and without its caches, with and without connection reuse, how long a check keeps its answer after a write and how soon it fails without OpenFGA, in a private Compose project; `iterations=<n>` requests per variant. Prints the report with the machine and its load and keeps it in `var/authz-bench/`. Manual only |
| `make test-infra` | Check the databases and roles, and reach PostgreSQL, Valkey and Mailpit from a container of the PHP development image |
| `make test-authentik` | Check Authentik: the discovery document, the blueprints and what they provision, applying them again, the worker, a login of each test user, the token profile and the authentication events, from a container of the PHP development image and from the host; `tokens=write` and `events=write` write the fixtures again. Needs `curl` on the host |
| `make test-login` | Sign in to the web application as `alice` through Traefik and Authentik and check the redirect, the session cookie, the session and token store in Valkey, the login hook the web application calls, the name of `identity` on the landing page, the endpoints of `identity` with her access token, and a new login when `identity` refuses it |
| `make test-notification` | Run `notification` and its consumer against a private broker, PostgreSQL, Mailpit, VictoriaLogs and VictoriaTraces: one email with its link for each command and none for a delivery again, dead letters of an invalid command, an expired invitation and a refused email, a stopped mail server, only health endpoints, and no link or address in a log, a trace or a dead-letter header. Remove the project and its volumes on exit |
| `make test-conformance` | Run the login of the web application and the token checks of `identity` and `audit` against Authentik and against a mock OIDC provider with other tokens, switching the three by their OIDC settings alone; `provider=<name>` runs one of the profiles in `tests/conformance/profiles` |
| `make lint` | Check the PHP code with PHP-CS-Fixer and Rector and the shell scripts with ShellCheck |
| `make fix` | Apply the Rector and PHP-CS-Fixer changes |
| `make stan` | Run PHPStan at the maximum level, including the architecture tests |
| `make deptrac` | Check the layer rules with Deptrac |
| `make shellcheck` | Check every shell script of the repository with ShellCheck |
| `make composer-audit` | Check every lockfile for known security advisories |
| `make test` | Run PHPUnit; `suite=unit` or `suite=integration` runs one suite. Starts PostgreSQL, Valkey and OpenFGA first, unless only the unit suite runs |
| `make qa` | Run `lint`, `stan`, `deptrac` and `test`; fails when any of them fails |
| `make test-qa` | Check the QA toolchain itself against passing and failing fixtures |
| `make test-ci` | Check the scripts that pick the CI jobs, check the naming rules and look for provider names against their cases |
| `make neutrality` | Check that no code of the apps, the packages and the service template names an OIDC provider or its host |
| `make conventions` | Check the branch name and the commits of the current branch against the naming rules |
| `make affected` | Show which projects and checks CI runs for the changes since `base=<revision>`, by default since the branch left `origin/main` |
| `make test-new-service` | Generate a throwaway service, check it from the generator to the running container and the prod image, and remove it. Needs `curl` on the host |

The quality targets run on every app and package, or on one with `service=<name>`, `package=<name>` or `path=<directory>`.

### Quality checks

`make qa` is the check every change has to pass. It runs PHP-CS-Fixer with the PER coding style, Rector in check mode and ShellCheck, PHPStan at the maximum level with strict rules and the PHPat architecture tests, Deptrac with the layer rules, and PHPUnit. All of them run in the `qa` container, built on the PHP development image, so the host needs neither PHP nor Composer; the first run installs the tools, which needs network access. `make fix` applies what PHP-CS-Fixer and Rector can fix.

Every app and package extends the shared configuration at the repository root: `phpstan.base.neon`, `rector.base.php`, `deptrac.base.php` and `.php-cs-fixer.dist.php`. The rules are described in [CLAUDE.md](CLAUDE.md); the tool versions and their known limits on PHP 8.6 are in [docs/versions.md](docs/versions.md).

In worker mode a shared service must reset request state before the next request. `make stan` checks property writes and local statics. `make test-qa` runs the passing and failing examples. The tenant connection refuses Doctrine result caching so that every read goes through row-level security. See [the worker conventions](CLAUDE.md#code-conventions).

### Continuous integration

GitHub Actions runs [.github/workflows/ci.yaml](.github/workflows/ci.yaml) on every pull request and every push to `main`. It runs only what a change affects: `make qa` for each app and package that changed or depends on a changed package, the prod image of each such app, and the image, edge, template, QA toolchain, infrastructure and login checks when their files change. A change under a migrations directory runs `make test-rls` for every database service. Deptrac and ShellCheck run on every code change. Documentation alone outside migration directories runs nothing. `make affected` prints locally what CI would run. The single `ci` check sums up the jobs and is required before merging. The rules are in [CLAUDE.md](CLAUDE.md#continuous-integration).

### Contributing

Every change belongs to a Jira story and has a branch `GM-<n>-<slug>`. Its commits are Conventional Commits that end in the story's key, such as `feat(identity): add tenant status machine (GM-34)`. Its pull request follows the template and goes through the AI review loop before the owner merges it. CI checks the branch and commit names on every pull request. The rules, the review loop and the definition of done are in [CLAUDE.md](CLAUDE.md#git-workflow).

### Local HTTPS

The stack is reached through Traefik at `https://<name>.gm.localtest.me`. `localtest.me` is a public DNS name whose subdomains all resolve to loopback, so nothing has to be added to the hosts file. Traefik publishes ports 80 and 443 on `127.0.0.1` only; HTTP redirects to HTTPS.

| Host | What |
|---|---|
| `app.gm.localtest.me` | Web application |
| `api.gm.localtest.me` | Service APIs, each under `/<service>/`, such as `https://api.gm.localtest.me/identity/v1/…` |
| `auth.gm.localtest.me` | Authentik |
| `grafana.gm.localtest.me` | Grafana |
| `kafka.gm.localtest.me` | Read-only Kafbat UI with the `events` profile |
| `temporal.gm.localtest.me` | Temporal UI with the `temporal` profile |
| `mail.gm.localtest.me` | Mailpit |
| `oidc.gm.localtest.me` | The mock OIDC provider, under `/realm/`, while `make test-conformance` runs |
| `traefik.gm.localtest.me` | Traefik dashboard |

Traefik returns 404 for services outside the running profiles. The host `oidc.gm.localtest.me` answers only during `make test-conformance`.

`make certs` writes a wildcard certificate, its key and the root certificate of the issuing CA to the git-ignored `docker/certs/`:

- With mkcert on the host it uses the host's CA, which `mkcert -install` makes trusted in the system store and in the browsers.
- Without it, or with `make certs mkcert=container`, it builds mkcert in a container, keeps a CA of its own in the git-ignored `docker/mkcert/ca/` and prints the commands that make this machine trust it.

`make doctor` tells whether the result works. It needs `openssl` and `curl` on the host for the certificate, trust and HTTPS checks, and says how many checks it skipped without them. When a router or DNS filter with rebind protection refuses names that point to loopback, it prints the lines to add to the hosts file instead.

Inside the Docker network the same names are network aliases of Traefik, so a service reaches `https://auth.gm.localtest.me` under the URL the browser uses. The development image trusts the root certificate when it is mounted at `/usr/local/share/mkcert/rootCA.pem`.

### PHP base images

Every PHP service builds on one image from [docker/frankenphp/Dockerfile](docker/frankenphp/Dockerfile): FrankenPHP 1.14 on thread-safe PHP 8.6 with the extensions the platform needs.

| Target | Compose service | Contents |
|---|---|---|
| `dev` | `frankenphp-dev` | Xdebug (off until `XDEBUG_MODE` is set), Composer, Git, `php.ini-development`. Trusts the mkcert root CA mounted at `/usr/local/share/mkcert/rootCA.pem`, also when the container runs as a user other than root |
| `prod` | `frankenphp-prod` | No development tooling and no compiler, `php.ini-production`, OPcache without timestamp checks. Runs as user `app` (uid 10001) without capabilities |

Both serve plain HTTP on port 8080; TLS terminates in front of them. The two services exist only to be built (`scale: 0`), so `make up` never starts them. The extension versions, and why some of them are pinned or patched, are in [docs/versions.md](docs/versions.md).

### Databases, Valkey and Mail

PostgreSQL 19 runs in the `core` profile with one database per service and three roles each, so that row-level security applies to the application:

| Role | Used by | Can |
|---|---|---|
| `<service>_owner` | Migrations | Own the database and create the schema |
| `<service>_app` | The running service | Read and write rows; row-level security applies |
| `<service>_system` | Explicit cross-tenant jobs | Read and write rows, bypassing row-level security |

The services are `identity`, `audit` and `notification`. Each database has a test twin, such as `identity_test`, with the same roles, and `platform_test` serves the integration tests of the shared packages. `make up` runs `postgres-init` every time, which creates whatever is missing and takes back privileges granted by hand, so a service added to its list in `compose.yaml` gets its databases on the next `make up`.

`make psql db=identity` opens psql as `identity_app`; add `role=owner` or `role=system` for the other roles. From the host, PostgreSQL listens on `127.0.0.1:5432` (`POSTGRES_PORT` in `.env`), with the password `POSTGRES_PASSWORD` for every role. Valkey (sessions and caches) and Mailpit's SMTP port are reachable inside the Docker network only; https://mail.gm.localtest.me shows the mail.

### Kafka

Start the local broker and the read-only UI with Traefik; `kafka-init` creates the topics of the catalog before `make up` returns. Inspect them:

```bash
make up profiles="core authz temporal events"
docker compose --profile core --profile events exec kafka /opt/kafka/bin/kafka-topics.sh --bootstrap-server kafka:9092 --describe
```

Open [Kafbat UI](https://kafka.gm.localtest.me) and select **local → Topics → audit.events.v1 → Messages**. For the broker alone, run `docker compose --profile core --profile events up -d --wait kafka kafka-init kafka-ui`; the relays of `events` extend their services of `core`, so Compose needs both profiles to read the project. Kafbat UI publishes no port, so only Traefik of the `core` profile reaches it. Only containers on the Compose network can connect to `kafka:9092`. To send a sample to the broker and check the UI without adding records to your development topics, run `make test-kafka` in a separate, temporary stack.

Run `make test-kafka-client` to reproduce the [client comparison](docs/versions.md#kafka-client-probe). The runner builds a CLI image, starts its own broker and removes the private stack on exit. Each expected `Killed` line comes from interrupting a producer during a delivery callback.

[The catalog](contracts/events/topics.csv) lists each topic and its partition count, retention in milliseconds and cleanup policy. `kafka-init` applies it whenever the `events` profile starts; run `make topics` after edits to a running stack, or `make topics catalog=<path>` for another catalog file. It creates missing topics, updates retention and cleanup policy and refuses partition count changes that could remap keys. Removing a line leaves the topic intact on the broker, but `make test-events` refuses to remove a topic that is on `main`; see [Event contracts](docs/conventions/events.md). The broker never creates a topic on first use. Data survives `make down` in the `kafka-data` volume.

### Authorization

OpenFGA decides every permission. Its model is [contracts/authz](contracts/authz): `fga.mod` lists one module per service, and each `*.fga.yaml` next to it holds the model tests.

```bash
make fga-test                          # runs the model tests, then fails unless an assertion needs every part of every relation
docker compose --profile authz up -d   # OpenFGA and its PostgreSQL alone
make fga-apply                         # creates the store garden-manager once and writes the model when it changed
```

`make fga-apply` writes `OPENFGA_API_URL`, `OPENFGA_STORE_ID` and `OPENFGA_MODEL_ID` to `var/openfga/<project>.env`, which the services read; `make up` runs it before it starts them. `identity` and `audit` ask OpenFGA for every permission in development too, so `make up` refuses a set of profiles that starts them without `authz`, and `make doctor` reports an `.env` whose `COMPOSE_PROFILES` lacks it: an `.env` created before OpenFGA came still has `COMPOSE_PROFILES=core`, so add `authz` to it.

In development `identity` writes the tuples as a cell does: the request that creates an organization or a tenant writes them once it commits, and `identity-reconcile` writes those of every row at its start and then every day; with `events`, the projector `identity-consumer` writes them too. On a stack with data from before these tuples, `make up` therefore restores the tuples of every tenant and owner. Organizations created before their creators became their admins have no admin, and no tenant can be created in them: run `make reset`, or create a new organization. OpenFGA answers at `http://openfga:8080` inside the Docker network only. Run the CLI against it with `docker compose --profile authz run --rm fga fga store list`.

PHP code calls OpenFGA through `packages/platform-authz`, a thin client of its HTTP API that names the model of `OPENFGA_MODEL_ID` in every Check, BatchCheck and Write. OpenFGA keeps the answers of Check for 10 s and drops them about a second after a write while checks run, so a check right after a write may still give the earlier answer unless it asks for higher consistency. `make bench-authz` measures the client and the caches.

### Workflows

Temporal runs the processes of several steps, such as the provisioning of a new tenant: without it a tenant that a sign-up or the form of `web` creates stays *Being set up*. `make up` starts it by default. Alone it starts with:

```bash
docker compose --profile temporal up -d
```

The first start compiles ext-grpc for the image of the worker, which takes about 13 minutes on 8 cores. An `.env` created before still has `COMPOSE_PROFILES=core,authz`: add `temporal` to it, as `make doctor` reports. [The Temporal UI](https://temporal.gm.localtest.me) needs Traefik of `core`. [Workflows](docs/conventions/workflows.md) explains how to add a workflow, an activity and a worker, how the code reloads and how to replay a history.

### Services

A service is generated from `templates/service`:

```bash
make new-service name=garden   # creates apps/garden and wires it into compose.yaml and postgres-init
make up                        # installs its dependencies, creates its databases, starts it and applies its migrations
make migrate service=garden    # applies new migrations as garden_owner without the rest of make up
make qa service=garden         # checks it
```

The generated service is a Symfony 8.2 and API Platform 5 application in FrankenPHP worker mode. It answers at `https://api.gm.localtest.me/<name>/`: the API in plain JSON under `/v1`, `/health/live` and `/health/ready` outside it, and every error as an RFC 9457 problem in `application/problem+json`. Every request but the health endpoints needs an access token of the OpenID Connect provider of the cell and is a 401 without one, and OpenFGA answers its permission checks, in its tests too. It connects to its database as its `app` role, to Valkey and to Mailpit; migrations run in a separate container as the `owner` role. Its `Example` module shows the shape of a module with a command, a query, persistence, an API resource and their tests; replace it with the service's own modules. Every Doctrine entity of a service is marked audited or not: a command that creates, changes or deletes an audited entity writes an audit event of its tenant to `audit.events.v1`, as [Audit of data changes](docs/conventions/audit.md) describes. The Dockerfile builds a `dev` and a `prod` target from the repository root.

### Compose profiles

`compose.yaml` splits the stack into profiles so that only what is needed runs.

| Profile | Contains |
|---|---|
| `core` | Traefik, the application services, PostgreSQL, Valkey, Authentik, Mailpit, the OpenTelemetry Collector |
| `events` | Kafka, `kafka-init`, Kafbat UI, the outbox relays and the consumers |
| `authz` | OpenFGA with a PostgreSQL of its own, and the fga CLI for `make fga-apply` and `make fga-test` |
| `temporal` | Temporal with a PostgreSQL of its own, its UI, the worker and the starter of `identity` and the `temporal` CLI |
| `obs` | VictoriaMetrics, vmalert and `vmalert-tool` for the unit tests of its rules, VictoriaLogs, VictoriaTraces, Grafana |

`make up` starts the profiles listed in `COMPOSE_PROFILES` in `.env`, which is `core,authz,temporal` by default. Pass a list to start a different set once; a set with `core` or `events` needs `authz` too, since `identity` and `audit` ask OpenFGA for every permission, and one with `core` needs `temporal` for new tenants:

```bash
make up profiles="core authz temporal events obs"
```

`make down`, `make reset`, `make ps`, `make logs`, `make sh` and `make build` always act on every profile.

### Configuration

`.env.dist` holds every variable Docker Compose reads, with its default. The Makefile copies it to `.env` on first use; `.env` is git-ignored and is the place for local changes. An existing `.env` is never overwritten, so a variable added to `.env.dist` later has to be copied over by hand. Compose stops with a message that names the variable when an older `.env` lacks one.

The `OIDC_*` variables are the OIDC settings of the web application and the APIs, as ADR-020 names them; `.env.dist` points them at the Authentik of development. Another provider is another set of these values and nothing else: `tests/conformance/profiles` holds the sets `make test-conformance` checks. The `*_SERVICE_CLIENT_SECRET` variables are the secrets of the clients of the services, which [Service identities](docs/conventions/service-identities.md) describes.

### Repository layout

```
apps/        web/ identity/ audit/ notification/
packages/    platform-*   technical shared code only, no domain types
contracts/   events/ openapi/ authz/ temporal/
docker/      images and local infrastructure configuration
deploy/      charts/ argocd/ environments/
tests/       e2e/ isolation/ conformance/ qa/ template/ ci/ login/ temporal/ workflow-start/
tools/       qa, new-service, build, affected, and one Composer project per QA tool
docs/        versions.md conventions/ runbooks/
.github/     the CI workflow
```

## License

Garden Manager is free software under the [GNU Affero General Public License v3.0](LICENSE).
