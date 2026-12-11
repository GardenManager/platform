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
templates/   service/     the template of make new-service
tests/       e2e/ isolation/ conformance/ qa/ template/ ci/ login/
tools/       qa, new-service, build, affected, and one Composer project per QA tool
.github/     workflows/ci.yaml and the actions it uses
docs/        versions.md conventions/ runbooks/
```

## Development environment

Everything runs in Docker through the root Makefile. Do not install anything on the host and do not run PHP, Composer or Node directly on it. The working copy lives on a local disk; do not move it to a network share.

`make help` lists the targets. Keep this section in step with the Makefile in the same change that adds, removes or changes a target.

| Target | Use |
|---|---|
| `make certs` | Create the wildcard certificate of `*.gm.localtest.me` in the git-ignored `docker/certs/` and restart the running containers. Uses the host's mkcert when there is one, otherwise mkcert in a container with its CA in the git-ignored `docker/mkcert/ca/`; `mkcert=host` or `mkcert=container` forces one |
| `make doctor` | Check this machine: Docker, name resolution, ports 80 and 443, the certificate and its trust. Exits non-zero when a check fails |
| `make up` | Install the Composer dependencies of every app and package where they are missing or older than the lockfile, then start the stack in the background, wait until it runs and apply the migrations of every service whose `<name>-migrate` container is in the started profiles, as `make migrate` does. Starts the profiles in `COMPOSE_PROFILES` from `.env` (`core` by default); `profiles="core events"` overrides the set for one call. Creates the certificate first when it is missing |
| `make down` | Stop and remove the containers of every profile; volumes are kept |
| `make reset` | Remove the containers and volumes of every profile. Destroys all local data and does not ask |
| `make ps` | Show the containers of the stack |
| `make logs` | Logs of every service or of `service=<name>`. It follows by default and never returns: use `make logs follow=0` in a non-interactive session; `tail=<n>` sets the history |
| `make sh service=<name>` | Shell in a running container. Reads commands from standard input when there is no terminal |
| `make psql` | psql in the running PostgreSQL as the superuser; `db=<database>` connects to that database as its `app` role, `role=owner` or `role=system` picks another of its roles. Uses the socket, without a password |
| `make build` | Build the images of every service or of `service=<name>` (several names in quotes), the FrankenPHP base images included. `target=prod` builds the prod image of every app or of `service=<name>` as `<project>-<name>-prod`. `cache=gha` reads and writes the GitHub Actions cache and works on a runner only |
| `make new-service name=<name>` | Generate `apps/<name>` from `templates/service`, include its `compose.yaml` from the root one and add its databases to `postgres-init`, then run `make fix` on it. Refuses an invalid name, a reserved one (`web`, `platform`, …) or an existing service before writing anything |
| `make migrate service=<name>` | Apply the migrations of a service in its one-off `<name>-migrate` container, as the `owner` role |
| `make migrate-diff service=<name>` | Generate a migration of a service from its mapping in the same container; run `make migrate` first, and `make fix` after. It writes SQL statements: rewrite them with the schema API, as the code conventions ask |
| `make test-images` | Build the FrankenPHP base images and check them from the inside: required extensions, dev and prod setup, requests in worker mode. Meant to be called by CI |
| `make test-edge` | Start Traefik and a stand-in service, then check name resolution and certificate trust from inside a non-root container and from the host, and what `make doctor` reports for names that do not resolve and for broken certificates. Needs `curl` and `openssl` on the host. Leaves Traefik running. Meant to be called by CI |
| `make test-infra` | Start Traefik and the data services, then check every database and role from the catalog and by connecting as each role, let `init.sh` add a database and take back grants, memberships and settings made on it by hand, and reach PostgreSQL, Valkey and Mailpit from a non-root container of the dev base image; then make `postgres-init` exit through a Compose override, check that `make test` prints its error, and start it again. Leaves the services running. Meant to be called by CI |
| `make test-authentik` | Start Traefik and Authentik and wait for `authentik-init`, set the built-in blueprint `system/providers-oauth2.yaml` to `error` in Authentik's database and recreate `authentik-init`, then check from a non-root container of the dev base image the discovery document of `web` with its certificate, that every blueprint instance is successful, the application, provider, users and groups through the API, that applying the blueprints again changes nothing, the worker and a login of each test user; then the token profile: the tokens `alice` gets through the authorization code flow with PKCE for `web` and for two temporary clients, checked and compared, normalized, with `docker/authentik/tokens/`, which `tokens=write` writes again; from the host, the discovery document, the health of the containers and that the last line of `authentik-init` names the marked blueprint before the two of the repository. Needs `curl` on the host. Leaves the services running. Not run by CI |
| `make test-login` | Start `web` and `identity` with Authentik and apply the migrations of `identity`, then sign in to `web` as `alice` from a non-root container of the dev base image, through Traefik and the Authentik login API: the redirect to Authentik with an S256 code challenge, the landing page with her name, `__Host-gm_session` as the only cookie with `Secure`, `HttpOnly` and `SameSite=Lax`, no token in a cookie, the HTML or the session payload, the tokens encrypted in the token store, the same principal id at two logins, a request restarting the lifetime of the tokens with the session's, her record in `identity` after the login hook that `web` calls, `GET /v1/me` and the login hook of `identity` with her access token and their 401 problems without one, her new name in `identity` after renaming her at Authentik and logging in again, shown also by the landing page of her earlier session, a new login when `identity` refuses the access token of a session, a new login once the session key is deleted from Valkey, and a failed callback landing on `/login/failed`. Leaves the services running. Meant to be called by CI |
| `make lint` | PHP-CS-Fixer and Rector in check mode, and ShellCheck on the shell scripts, found by extension or shebang. `service=<name>`, `package=<name>` or `path=<dir>` limit this and the next five targets to one project; without them they run on every app and package and on the tooling |
| `make fix` | Apply the Rector and then the PHP-CS-Fixer changes |
| `make stan` | PHPStan at the maximum level, with the PHPat architecture tests |
| `make deptrac` | The layer rules |
| `make shellcheck` | ShellCheck on every shell script of the repository, found by extension or shebang |
| `make test` | PHPUnit; `suite=unit` or `suite=integration` runs one suite. Starts PostgreSQL and `postgres-init` first, unless only the unit suite runs |
| `make qa` | `lint`, `stan`, `deptrac` and `test` in sequence, PostgreSQL started first. Every step runs; `qa` fails when one of them fails. The gate of the definition of done |
| `make test-qa` | Check the QA toolchain against the passing and failing fixtures in `tests/qa/fixtures`. Meant to be called by CI |
| `make test-ci` | Check `tools/affected`, which picks the CI jobs, and `tools/check-conventions` against the cases in `tests/ci`. Runs on the host and needs only `sh` and `git` |
| `make conventions` | Check the branch name and every commit since `base=<revision>` (by default since `HEAD` left `origin/main`) against the naming rules of [Git workflow](#git-workflow); `head=` overrides `HEAD`; the branch is `branch=`, else `GITHUB_HEAD_REF`, else the current branch |
| `make affected` | Print the projects and checks CI runs for the changes since `base=<revision>`, by default since `HEAD` left `origin/main`, the working tree and untracked files included; `base=all` prints everything |
| `make test-new-service` | Generate the throwaway service `probe`, check the generator, `make qa`, the routes through Traefik, the migrations and their owner, mail, Valkey and the prod image, then remove the service, its databases, roles and images. Needs `curl` on the host. Meant to be called by CI |

- Compose profiles are `core`, `events`, `authz`, `temporal` and `obs`; `compose.yaml` documents what belongs in each. Every service belongs to exactly one profile.
- A `placeholder` service stands in for the profiles that have no service yet (`events`, `authz`, `temporal`, `obs`). The change that adds the first service to a profile removes that profile from the placeholder; the change that empties the list deletes the placeholder and its volume.
- The FrankenPHP base images are built from `docker/frankenphp/Dockerfile` (targets `dev` and `prod`) through the build-only services `frankenphp-dev` and `frankenphp-prod` in the `core` profile; `scale: 0` keeps `make up` from starting them. A service image builds on one through `build.additional_contexts` (`base: service:frankenphp-dev`) and `FROM base`. A change to the base images runs `make test-images` and updates the versions in `docs/versions.md`.
- Traefik is the only entry point: it publishes ports 80 and 443 on `127.0.0.1` and terminates TLS with the certificate from `docker/certs/`. The hosts are `<name>.gm.localtest.me`, a public DNS name that resolves to loopback.
- A host name of the stack is added in two places in the same change: the network aliases of `traefik` in `compose.yaml` and `DEV_HOSTS` in the Makefile. Without the alias the name resolves to loopback inside a container and never reaches Traefik.
- A service is routed with labels: `traefik.enable: "true"`, a `traefik.http.routers.<name>.rule` with its `Host(...)`, and `traefik.http.services.<name>.loadbalancer.server.port`. Routers use the HTTPS entry point and the certificate by default. `docker/traefik/compose.check.yaml` is a working example.
- Every service API shares `api.gm.localtest.me`: the router of a service matches ``PathPrefix(`/<name>/`)`` and strips the prefix, so the service sees `/v1/…` and `/health/…`, and Symfony reads the public prefix from the trusted `X-Forwarded-Prefix`. `https://api.gm.localtest.me/identity/v1/tenants/{tenantId}/…` reaches `/v1/tenants/{tenantId}/…` of `identity`.
- A service lives in `apps/<name>` with its own `compose.yaml`: the service in `core` and the one-off `<name>-migrate`, which `make up` and `make migrate` start with the `owner` role. The root `compose.yaml` includes it with `env_file: .env`, the root one; without it Compose would interpolate with the Symfony `.env` of the service. The service image builds from the repository root with `apps/<name>/Dockerfile` and its `Dockerfile.dockerignore`, which lets only the service and `packages/` into the context; the base images come in as the contexts `base-dev` and `base-prod`.
- PHP service containers run as the developer: the Makefile exports `HOST_UID` and `HOST_GID`, and `.env.dist` has defaults for Compose run without it. The dev container mounts the service at `/srv/gm/apps/<name>` and `packages/` read-only at `/srv/gm/packages`, so the relative symlinks of the Composer path repositories resolve; FrankenPHP runs in worker mode and restarts the workers when PHP or YAML in `src/`, `config/` or a package changes.
- A PHP service bind-mounts `./docker/certs/rootCA.pem` read-only at `/usr/local/share/mkcert/rootCA.pem`, with `bind.create_host_path: false`; the dev image adds it to its trust store at start, as root or as any other user.
- `.env.dist` holds every variable Compose reads. The Makefile copies it to the git-ignored `.env` on first use and never overwrites an existing `.env`. A change that makes Compose read a new variable adds it to `.env.dist`, and `compose.yaml` reads it at least once as `${NAME:?copy NAME from .env.dist to .env}` so that an older `.env` stops Compose with that message.
- PostgreSQL 19, Valkey and Mailpit run in `core`. Every service with a database has `<name>` and the test twin `<name>_test`, both owned by `<name>_owner`, with `<name>_app` (DML, subject to row-level security) and `<name>_system` (DML, `BYPASSRLS`). `platform_test` with the `platform_*` roles is for the integration tests of `packages/`. `SERVICE_DATABASES` and `TEST_DATABASES` of `postgres-init` in `compose.yaml` list the names; `web` has no database.
- `docker/postgres/init.sh` is idempotent and runs whenever `postgres-init` starts. It creates what is missing and resets the role attributes, settings and memberships and every privilege on the databases, their `public` schema, the owner's default privileges and the large-object functions, revoking with `CASCADE` whatever it did not grant itself; it never touches the tables and functions that migrations create. `make up` recreates `postgres-init` every time, so a name added to the lists or a change to the script takes effect on the next `make up`. The container then idles and reports healthy, so a service that needs its database depends on `postgres-init` with `condition: service_healthy`. Removing a name drops nothing.
- Privileges: only the three roles of a name connect to its databases, and no service role connects to `postgres` or `template1`. Through default privileges, `app` and `system` get `SELECT, INSERT, UPDATE, DELETE` on the tables and `USAGE, SELECT` on the sequences that `owner` creates in `public`, `CONNECT` on the database and `USAGE` on the schema; nothing else: no DDL, temporary tables, large objects, `TRUNCATE`, `REFERENCES`, `TRIGGER` or `MAINTAIN`. Functions that `owner` creates are executable by nobody else until a migration grants `EXECUTE` on each one to `app` or `system`. A migration may also narrow the grants of a table, as the `audit` table will.
- Connection contract: a service container receives only its `app` role in `DATABASE_URL`, and the `system` role in `DATABASE_SYSTEM_URL` once a story needs it. Migrations run in a separate one-off container whose `DATABASE_URL` uses the `owner` role, so a running service never holds owner credentials. The form is `postgresql://identity_app:${POSTGRES_PASSWORD}@postgres:5432/identity?serverVersion=19.0&charset=utf8`; the test environment adds the `_test` suffix to the database name. Valkey is `redis://valkey:6379`, mail goes to `smtp://mailpit:1025` and shows at `https://mail.gm.localtest.me`.
- Authentik 2026.11 is the OIDC provider of development, in `core`: `authentik-server` at `https://auth.gm.localtest.me`, `authentik-worker`, and `authentik-postgres`, a PostgreSQL 18 of its own outside the role model, because Authentik supports PostgreSQL 14 to 18. The blueprints in `docker/authentik/blueprints`, mounted at `/blueprints/custom`, provision the confidential OIDC client `web` (issuer mode global, subject mode user UUID) with its application, and the test users `alice` (groups `gm-users` and `gm-admins`) and `bob` (`gm-users`). The worker applies a blueprint again when its file changes.
- `authentik-init` runs `docker/authentik/init.php` at every start: it waits until the worker has no blueprint task left, applies again, one at a time, every blueprint instance that is not successful and the two blueprints of the repository, checks that every enabled instance is successful and requests the discovery document of `web` through Traefik, then idles and reports healthy. `make up` recreates it every time, as it does `postgres-init`, so `make up` returns only when the client and the test users exist, and a changed blueprint or `WEB_OIDC_CLIENT_SECRET` takes effect on the next `make up`. A service that needs Authentik depends on `authentik-init` with `condition: service_healthy`.
- `postgres-init` and `authentik-init` idle once they succeed and exit when they fail, and `up --wait` names an exited container without its error. `docker/init-logs.sh` prints the logs of an init container that exited; the Makefile calls it when an `up --wait` of `make up`, `make test`, `make qa`, `make test-infra`, `make test-authentik` or `make test-login` fails.
- Authentik's secrets come from `.env`: `AUTHENTIK_SECRET_KEY`, the password and API token of the admin `akadmin` (`AUTHENTIK_BOOTSTRAP_PASSWORD`, `AUTHENTIK_BOOTSTRAP_TOKEN`), the client secret `WEB_OIDC_CLIENT_SECRET` and the test users' `DEV_USER_PASSWORD`. Its database uses `POSTGRES_PASSWORD`. The bootstrap values and the test users are created once, so changing them needs `make reset`: a blueprint that updated a user would set its password again on every apply. A changed client secret reaches Authentik on the next `make up`. A change to `docker/authentik` runs `make test-authentik`.
- `web` lives in `apps/web` and is not generated from the template: it has no database and no API Platform, and it does not load `PlatformApiBundle`, which answers every error with a problem document; it registers the health endpoints of `platform-api` itself. Traefik routes `app.gm.localtest.me` to it. Its firewall signs users in with Symfony's `oidc_login` (authorization code flow with PKCE, `/oidc/start` and `/oidc/callback`; a failed callback lands on `/login/failed`) from the settings of ADR-020, which its `compose.yaml` points at Authentik through Traefik; it depends on `authentik-init` and `identity`.
- The sessions of `web` are in Valkey under `web:session:<id>`, with the cookie `__Host-gm_session`. At login the tokens move from the security token to the token store, under `web:tokens:<session id>`, encrypted with XChaCha20-Poly1305 under `WEB_TOKEN_KEY` from `.env`, the key name as associated data; they expire, and are deleted, with their session. Neither the session payload nor the browser holds a token, and the ID token never goes to an API.
- `web` calls a service API through one scoped client per API in `framework.http_client.scoped_clients`, such as `identity.client` with the base URI `IDENTITY_API_BASE_URI` (`https://api.gm.localtest.me/identity/` through Traefik, set in its `compose.yaml`), 2 s to connect, 5 s in all and no redirects. Its `services.yaml` decorates each with `BearerTokenHttpClient` of `packages/platform-api-client`, which sends the access token that `SessionAccessTokenSource` reads from the token store and refuses an absolute or network-path URL, and `TraceContextHttpClient` of `packages/platform-observability`, which sends a `traceparent` and the `tracestate`. A typed client such as `HttpIdentityApi` takes its scoped client with `#[Target('identity.client')]`, calls it through `ApiClient` with paths without a leading slash, which stay under the base URI, and is the implementation of an interface in the `Application/Query` of its web module (`IdentityApi`), which other modules use. Never decorate the default `http_client` with the bearer token: it also calls Authentik.
- `ApiClient` of `platform-api-client` returns the JSON object of a 2xx answer and turns a problem into the exception of its status: `ApiUnauthenticated` (401), `ApiForbidden` (403), `ApiNotFound` (404), `ApiValidationFailed` (422, with its violations), `ApiClientError` (any other 4xx) and `ApiServerError` (5xx), each with the problem's `type`, `title`, `detail` and violations. A failed request, a timeout, an error without a problem document and a success without a JSON object are `ApiTransportFailed`. The messages name the method and the URL and never a token. Showing these to the user is the error-pages story's.
- At login `StartSessionOnLogin` (`LoginSuccessEvent`, priority -32, after `StoreTokensOnLogin`) calls the login hook of `identity`, `POST /v1/me/session`, without a body; when the call fails it undoes the login, deletes the stored tokens and throws `LoginHookFailed`. When an API refuses the access token of a signed-in user, as it does once the token expired, `RestartLoginOnRefusedToken` ends the login and the session with its tokens and redirects to the same page, which starts a new login; a refusal wrapped by Twig counts too, and a second refusal within 60 s of a restart is left to the error handling. The landing page shows the display name of `GET /v1/me`, else the principal id.
- `platform-observability` (`PlatformObservabilityBundle`) keeps the W3C trace context of each request in `RequestTraceContext`, the `TraceContext` service: a valid incoming `traceparent` is continued with a new parent id and its `tracestate` kept, otherwise a new sampled trace starts; it is reset after every request. Every outgoing call gets a child `traceparent` with a parent id of its own. It stands in for OpenTelemetry until the OpenTelemetry spike replaces the source of the context.
- `CELL_NAMESPACE` in `.env` is the UUID of the cell; `PrincipalIdFactory` of `packages/platform-security` derives a principal id as UUIDv5 of the subject in it. Changing it changes every principal id.
- A service API authenticates every request but the health endpoints with an access token, through `PlatformSecurityBundle` of `packages/platform-security`; `apps/identity/config/packages/security.yaml` is the firewall to copy. Its `ConfiguredAccessTokenHandler` reads the settings of ADR-020 from the environment (`OIDC_DISCOVERY_URL`, `OIDC_ISSUER`, `OIDC_AUDIENCES`, `OIDC_SUBJECT_CLAIM`, `OIDC_ACCESS_TOKEN_HANDLER`) and builds Symfony's `oidc` or `oidc_user_info` handler at runtime, and refuses an `azp` outside `OIDC_AUDIENCES`. With `oidc` the discovery document has to announce `OIDC_ISSUER`; an ID token of a listed client passes too. `ApiUserProvider` makes the principal id the user identifier, `AuthenticatedPrincipal` of `platform-cqrs` reads it, and `BearerChallenge` answers a missing or refused token with a 401 `unauthenticated` problem and the RFC 6750 challenge. The `compose.yaml` of the service sets the settings for Authentik through Traefik, and its tests use `StubOidcProvider` of `platform-security` as the mock response factory of the HTTP client.
- `identity` keeps a user record per principal id in `app_user`, which is not tenant data: `POST /v1/me/session`, the login hook, creates it on first use and stores the display name (`name`, else `preferred_username`) and the email of the access token when they changed; `GET /v1/me` only reads it and is a 404 `user-not-found` problem before the first login hook.
- `docker/authentik/check-tokens.php` pins the token profile that `web` and the APIs rely on; `docs/versions.md` describes it. A change of the Authentik version or of a provider setting that changes the tokens fails `make test-authentik` until the fixtures are written again with `tokens=write` and the difference is reviewed. The check creates the clients `token-check-second` and `token-check-default` through the API and deletes them again.
- Development credentials: the superuser `postgres` and every role share `POSTGRES_PASSWORD` from `.env`. The superuser gets it only when the data directory is created, so changing it needs `make reset`. PostgreSQL is published on `127.0.0.1:${POSTGRES_PORT}`; Valkey, without a password, and Mailpit's SMTP port are reachable inside the Docker network only.
- Changing the role model, its privileges or the connection contract is an architecture decision: raise it with the owner first. A change to `docker/postgres` runs `make test-infra`.
- New targets take lowercase variables (`service=`, `profiles=`, `name=`) and carry a `## description` so that `make help` lists them.
- `make build` runs `tools/build`: it takes the build definition that `docker compose build --print` gives and builds it with `docker buildx bake`, so tags and build contexts stay those of Compose. `make up`, `make migrate` and the `run --build` of the Makefile still build through Compose and reuse the same local build cache.
- There is no `make init`: `make up` sets up a fresh clone. It creates `.env` and the certificate when they are missing and installs the Composer dependencies of the apps and packages; the QA tools install on their first run. It applies the migrations of the services it starts, so a fresh clone can sign in after `make up`. Trusting the root certificate on the host stays a one-time manual step: `make up` and `make certs` print the commands when they create the certificate, and `make doctor` checks the trust. The end-to-end, isolation and conformance test targets do not exist yet; they arrive with the stories of the epics that need them.
- `templates/service` is a project in the shape of an app: `skeleton` and `Skeleton` are the placeholders `make new-service` replaces. It has its own lockfile, which `composer update` in `templates/service` refreshes (run Composer through the `qa` container). The packages come from the path repository `../../packages/*`, pinned to `dev-main` with no reference. A change to the template, `tools/new-service` or a package it uses runs `make test-new-service`.

## Quality toolchain

- Every QA tool runs in the `qa` container through `tools/qa`, called by the Makefile. The container is built on `frankenphp-dev`, runs as the host user and mounts the repository at its host path.
- PHPStan with its extensions and PHPat, Rector, PHP-CS-Fixer and Deptrac are installed in their own Composer projects under `tools/<tool>`, with committed lockfiles: one version for the whole repository. Each is its own project so that the tools' dependencies never mix with an app's autoloader. A version bump updates the lockfile and `docs/versions.md` in the same change.
- PHPUnit is a `require-dev` dependency of each app and package, because it runs their code.
- ShellCheck comes from the Debian package in the `qa` image. `.shellcheckrc` at the root holds its repository-wide settings; a single exception is a `# shellcheck disable=SCxxxx` directive on the line before.
- A project is a directory under `apps/` or `packages/` with a `composer.json`. It has `phpstan.dist.neon`, `rector.php`, `deptrac.php` and `phpunit.dist.xml`; the first three extend `phpstan.base.neon`, `rector.base.php` and `deptrac.base.php` at the root. PHP-CS-Fixer has one configuration for everything, `.php-cs-fixer.dist.php`. PHPUnit configurations cannot extend each other: start from `tests/qa/fixtures/valid/apps/demo/phpunit.dist.xml`.
- No PHPStan baseline or `ignoreErrors`, in any included file, no level below `max`, and no Deptrac `skip_violations`: `make stan` fails when the resolved PHPStan configuration ignores errors or lowers the level. Where an exception is unavoidable, use an inline `@phpstan-ignore <identifier>`.
- Tests: `tests/Unit` and `tests/Integration` mirror `src/` and are the PHPUnit suites `unit` and `integration`. `tests/Architecture` holds PHPat test classes, registered in the project's `phpstan.dist.neon` with the tag `phpat.test`; `make stan` runs them. Shared test doubles and fixtures live in `tests/Fixture`.
- Integration tests of a package use `platform_test`: the `qa` container gets `PLATFORM_TEST_DATABASE_URL` (`platform_app`) for the code under test and `PLATFORM_TEST_OWNER_DATABASE_URL` (`platform_owner`) to create the tables.
- Integration tests of an app use `<name>_test`: its `.env.test` builds `DATABASE_URL` (`app`) and `MIGRATIONS_DATABASE_URL` (`owner`) from the `POSTGRES_PASSWORD` of the `qa` container, and `tests/bootstrap.php` rebuilds the schema from the migrations as the owner before the tests run. `make test` and `make qa` start Valkey too.
- A package that ships PHPStan rules keeps them in `src/PHPStan` and lists them in an `extension.neon` at its root, which the projects using it include from their `phpstan.dist.neon`. Its rule tests extend PHPStan's `RuleTestCase`, which `tests/bootstrap.php` loads from `tools/phpstan`; `tools/qa` installs that tool before PHPUnit. Rule fixtures are one class per file under `tests/Fixture/PHPStan`, excluded from the package's own analysis.
- Layer rules, enforced by `deptrac.base.php`. In an app every directory in `src/` is a module, and a module holds only `Domain`, `Application` and `Infrastructure`:
  - `Domain` depends only on its own module's `Domain`, on PHP and on an allowlist: `Symfony\Component\Uid`, `Doctrine\Common\Collections`, the `Doctrine\ORM\Mapping` namespace for the mapping attributes, `Doctrine\DBAL\Types\Types`, and of the shared packages `GardenManager\Platform\Api\Exception`, the core exception type.
  - `Application/{Command,Query,View,Dto}` without the handlers is a module's API. Another module uses only that API, and only from its `Application` layer, its API included, and its `Infrastructure`.
  - `Application` does not depend on `Infrastructure`.
  - Only `Infrastructure` uses the classes and functions of the I/O extensions of PHP: `pdo` and its drivers, `sqlite3`, `redis`, `rdkafka`, `curl`, `opentelemetry` and `protobuf`. The pure-PHP OpenTelemetry API is not part of them.
  - A package under `packages/` depends on no app, declares no Doctrine ORM entity (no `Entity`, `MappedSuperclass` or `Embeddable` attribute) and has no `Domain` directory. Other Doctrine ORM classes, such as `ClassMetadata` for an SQL filter, are allowed.
  - A module with another directory or file in it, or a package with a `Domain` directory, stops `make deptrac` with an error.
  - Deptrac does not see calls to functions defined outside the project, such as `Symfony\Component\String\u()`.
- Changing the allowlists or the rules in `deptrac.base.php` is an architecture decision: raise it with the owner first.
- Symfony writes `config/reference.php` and `config/schema.json` of an app in debug mode. Both are git-ignored, and PHP-CS-Fixer, Rector and PHPStan skip `config/reference.php`.
- A change to a base configuration, `tools/qa`, the `qa` image or `tests/qa` runs `make test-qa`. The failing fixtures in `tests/qa/fixtures` fail on purpose; the repository-wide runs skip `tests/qa/fixtures`.

## Continuous integration

- `.github/workflows/ci.yaml` runs on GitHub Actions, on GitHub-hosted `ubuntu-24.04` runners: for every pull request, every push to `main` and by hand. A newer push to a pull request cancels the older run. The repository is public, the workflow has a read-only token and needs no secrets; never use `pull_request_target`.
- `.github/actions/setup` prepares every job that uses Docker: the containerd image store on the runner's own Docker Engine (Traefik watches `/var/run/docker.sock`, so the daemon must stay the runner's), Compose and Buildx at the versions in `docs/versions.md`, the runtime variables of the GitHub Actions cache, and the Composer cache in `var/qa/composer/cache` under a key of the job's own. Actions are pinned by commit SHA with the release in a comment.
- The `plan` job runs `make affected` against the target branch of the pull request, or the commit `main` pointed to before the push; a manual run and a push it cannot compare run everything. Every push to `main` runs on its own, so no commit of `main` goes unchecked. `make affected` shows locally what CI would run.
- `tools/affected` maps each changed path to projects and checks:
  - A change under `apps/<name>/` selects that app, if it has a `composer.json`.
  - A change under `packages/<name>/` selects the package and every project whose `composer.json` names it, directly or through other packages, and `test-new-service`.
  - `contracts/` selects every app.
  - `compose.yaml`, `.env.dist`, the `Makefile`, `docker/frankenphp/`, `docker/qa/`, the base configurations, `tools/qa` and the QA tool projects select every project. `tools/affected` and `tools/check-conventions` select the tooling project, `tools/new-service` the tooling project and `test-new-service`, and `tools/build` the tooling project, every app, `test-images` and `test-new-service`.
  - `deploy/` and `tests/ci/` select no project; only the cross-cutting job runs.
  - CI does not run `make test-authentik`, but `make up` starts Authentik in every job that calls it, so `test-new-service` pulls the Authentik image from ghcr.io and waits for `authentik-init`. `docker/authentik/` selects `test-new-service` for that reason, and `test-login`.
  - `test-login` runs for `apps/web/`, `apps/identity/`, `tests/login/`, `docker/authentik/`, a package `web` or `identity` requires, directly or through other packages, `compose.yaml`, `.env.dist`, `docker/frankenphp/` and `tools/build`.
  - Documentation alone (`*.md`, `docs/`, `LICENSE`, `.gitignore`, `.editorconfig`) selects nothing, so it builds no image.
  - `.github/` and any path no rule names select every project and every check.
  - The check targets follow the paths listed in `tools/affected`: `test-images` the base images, `test-edge` Traefik, mkcert and the doctor scripts, `test-new-service` the template, what it is built from and `docker/authentik`, `test-qa` the QA toolchain, `test-infra` `docker/postgres`, `test-login` `web`, `identity` and Authentik.
- `test-ci` runs on every change, because `plan` runs the `tools/affected` of the change itself.
- The `conventions` job runs on every pull request: `make conventions` on the commits of the pull request, the second parent of its merge commit, and on its branch name, which `tools/check-conventions` reads from `GITHUB_HEAD_REF`. A branch passed as `branch=` goes through make, which expands a `$` in it.
- One `qa <project>` job per selected project runs `make qa path=<project>`; for an app it then builds the prod image with `make build service=<name> target=prod cache=gha`, even when `qa` failed.
- The `Cross-cutting` job runs on every change that is not documentation alone: `make deptrac` on every project and `make shellcheck`, which runs even when Deptrac failed. A repository-wide guard belongs here.
- A service image installs its Composer dependencies with a BuildKit cache mount. On a runner the mount starts empty; there the layer cache covers unchanged dependencies.
- Images build with `cache=gha`: `tools/build` gives every service it builds its own cache scope (`<service>`, or `<service>-prod` for a prod image) and writes it with `mode=max`, so the scope also holds the base image layers. A job first builds the images its make targets build through Compose (`make build service=qa cache=gha`, the FrankenPHP base images), so that Compose finds them in the local cache. Caches written on `main` are readable by every pull request; a pull request's own caches only by itself.
- `ci` is the only required status check on `main`, set by a repository ruleset. It needs every other job and fails when one of them failed or was cancelled; a skipped job counts as passed.
- A new check target that CI should run gets, in the same change, a rule in `tools/affected`, a case in `tests/ci/check-affected.sh`, an output and a job in the workflow, and an entry in the `needs` of `ci`.

## Code conventions

- Module shape inside every service: `Application/{Command,Query,View,Dto}`, `Domain`, `Infrastructure`.
- CQRS: `packages/platform-cqrs` (`PlatformCqrsBundle`) configures `command.bus` (message kind, permission, validation, transaction) and `query.bus` (message kind, permission). Code dispatches through the `CommandBus` and `QueryBus` services, which take only a `Command` or a `Query`; both buses throw the exception of a single failing handler unwrapped. A `Query` names its result type with `@implements Query<Result>`, which `QueryBus::ask()` returns.
- A handler of a `Command` or `Query` sets `bus:` in `#[AsMessageHandler]`: one without it lands on every bus, and the bundle refuses a command or query handler on another bus. An application that sets its own middleware list for `command.bus` or `query.bus` keeps the bundle's middleware in it, in order and without anything between them, or the container does not build.
- A command or query that arrives from a transport is handled only when the transport verified it (`sign: true`), because the principal travels inside the message. API Platform providers and processors only translate HTTP to messages.
- Messages implement `Command` or `Query` from `platform-cqrs`, which require a `public Principal $principal`: `Principal::user()` with the principal id or `Principal::service()` with the service name.
- Fail-closed permissions: every command and query declares exactly one of `#[RequiresPermission('can_manage_members')]` or `#[NoPermissionRequired(reason: '...')]` with a constant, non-blank reason. Nothing else is accepted, at runtime or by the PHPStan rules in `packages/platform-cqrs/extension.neon`. `RequiresPermission` checks the tenant in the message's `tenantId` by default; `object: 'organization'` checks the one in `organizationId`, and so on: the `<object>Id` property is a public uid.
- Permission checks go to the `PermissionChecker` service. In `dev` and `test` it defaults to `StubPermissionChecker`, which allows everything and logs a warning per check, and `test` also has `InMemoryPermissionChecker`, which allows only what was granted. Any other environment has no default: the application aliases `PermissionChecker` to its checker, and the container refuses to build with either of the two. Another checker takes only an alias of `PermissionChecker`. The bundle's exceptions are unrecoverable, so a worker does not retry a denied message.
- Providers and processors take the principal from the `CurrentPrincipal` service of `platform-cqrs`. In `dev` and `test` it defaults to `DevelopmentPrincipal`, one fixed user; any other environment has no default, and the container refuses `DevelopmentPrincipal` there. A service that authenticates, as `identity` does, aliases it to `AuthenticatedPrincipal` in every environment; the template's prod configuration still aliases it to `NoAuthentication` (every request is unauthenticated, 401). Until the OpenFGA checker exists, the prod configuration of a service aliases `PermissionChecker` to `DenyingPermissionChecker`.
- Changing the declaration format, the checker interface or the middleware order is an architecture decision: raise it with the owner first.
- Errors: `packages/platform-api` (`PlatformApiBundle`) turns every exception into an RFC 9457 problem in `application/problem+json` with `type`, `title`, `status` and an optional `detail`. A domain or application failure the client can act on extends `ProblemException`, which fixes per class a stable slug `type()` such as `example-not-found`, an English `title()` and a 4xx `status()`; its message is the `detail` and reaches the client, its context goes to the logs only. An HTTP exception keeps its status and gets the slug of the status text as type (`not-found`); a failed command validation is 422 `validation-failed` with `violations`; anything else is 500 `internal-server-error`. Other messages reach the client only in debug mode. `platform_api.exception_status` maps exceptions of other libraries to a status.
- Health: `platform-api` serves `/health/live` (no dependency) and `/health/ready` (every `ReadinessCheck` service; `DatabaseCheck` and `RedisCheck` ship with it) outside `/v1`.
- API resources are DTOs in `Infrastructure/Http/Api` with a provider or processor; operations constrain ULID path variables with `Requirement::ULID` and read them with `UriVariables::ulid()`. A processor takes the id of a new resource from the domain (`Example::newId()`), puts it into the command and answers with the result of a query.
- Tenant boundary: repository lookups on tenant data take the tenant as the first parameter. A method that spans tenants carries an explicit attribute with a reason.
- No handwritten SQL in migrations and repositories. A migration builds its tables with the DBAL editors (`Table::editor()`, `Column::editor()`) and adds the SQL that `$this->platform` generates from them, such as `getCreateTableSQL()`; only what the schema API cannot express, such as grants and row-level security policies, is written as SQL. A repository uses the ORM or a query builder.
- Every route is declared tenant-scoped or tenant-less, and carries an audit classification.
- Classes are `final`; messages are `final readonly` and carry the tenant and the acting principal.
- Identifiers are ULIDs generated in the domain. Principal ids are the one exception.
- Tests mirror `src/` under `tests/Unit` and `tests/Integration`. Cross-cutting rules live in the PHPat architecture tests in `tests/Architecture` and in the PHPStan rules that shared packages ship.
- Shared packages never contain domain types; Deptrac enforces it.
- Tenant-defined fields use the shared custom-attribute (EAV) mechanism, not a per-module solution.
- Row-level security, OpenFGA and Kafka are not mocked in integration tests.
- No personal data or secrets in Kafka event topics or Temporal payloads; ids only.

## Comments

These rules hold for every file: code, tests, Dockerfiles, the Makefile, Compose files, shell scripts and configuration.

- Comment only where it gives context the code cannot: a non-obvious constraint, a trap, an opaque value such as a commit hash. Most code needs no comment.
- Keep it short, one line where possible, and say what, not why.
- No history: no earlier versions, what was tried, what used to fail, ticket keys or dates.
- No rationale: decisions and their reasons belong in `docs/versions.md`, Confluence or the commit message.
- Do not restate what the code or a name already says.
- A change rewrites or deletes the comments around it that break these rules.

## User-visible text

- Nothing user-visible is hard-coded.
- Translation keys are structured identifiers such as `common.plant.name`, never the English sentence.
- Plurals and variables use ICU MessageFormat.
- English is the only translation for now.

## Git workflow

- One branch and one pull request per Jira story. The branch is `GM-<n>-<slug>`, its slug lowercase words joined by hyphens: `GM-12-outbox-emitter`.
- A small fix that no open story covers, such as correcting the documentation of a finished epic, takes the key of its epic: `GM-1-make-up-is-init`. Its pull request title summarises the fix, its description states the fix's own acceptance criteria in place of a story's, and it goes through the same review loop.
- Every commit subject is a Conventional Commit that ends in the branch's key in parentheses: `feat(identity): add tenant status machine (GM-34)`. The types are `feat`, `fix`, `docs`, `style`, `refactor`, `perf`, `test`, `build`, `ci`, `chore` and `revert`; the scope is optional, lowercase, and may contain hyphens; a `!` after the type or scope marks a breaking change.
- **Never add a `Co-Authored-By` trailer to a commit message.**
- A story branch has no merge commits: rebase it onto `main` to take in newer changes.
- `make conventions` checks the branch name and the commits locally; the `conventions` job of CI checks every pull request, and fails `ci` when a rule is broken.
- The pull request title is `GM-<n>: <story or fix summary>`, and its description follows `.github/pull_request_template.md`.
- A pull request merges only with a passing `ci` check; a ruleset on `main` enforces it. The owner merges, with a merge commit, the only method the repository allows; GitHub then deletes the branch.
- The repository is public and licensed under the AGPL-3.0. Nothing secret is committed; the development defaults in `.env.dist` and the Symfony `.env` files are not secrets.
- Pushing the story branch, opening its draft pull request, and on it posting the reviews and answers, updating the description, and marking it ready are part of the review loop. Anything else visible outside this machine needs the owner's go-ahead.

## Review loop

Every story pull request goes through this loop before the owner merges it.

1. When `make qa` and the story's own checks pass, the implementing agent commits, pushes the branch and opens the pull request as a draft, filled in from the template.
2. It starts a review agent with a fresh context. The agent gets the diff against `main`, the story, this file and the ADRs the change touches, but none of the implementing agent's conclusions. It reviews without changing anything.
3. The review agent posts the round on the pull request with `gh pr review --comment`. Each finding names a file and line, gives a concrete failing scenario, and is marked blocking or non-blocking.
4. A finding is blocking when it is a correctness bug, a security issue, an unmet acceptance criterion, a broken rule of this file or of an ADR, a missing or wrong test for changed behaviour, or a failing check. Everything else is non-blocking: naming, optional simplification, wording, style the tools do not enforce.
5. The implementing agent verifies every finding against the code. It fixes the blocking ones in commits and answers each non-blocking one on the pull request, fixed or not and why.
6. A second round runs only when the first had blocking findings, and it checks only their fixes. There is no third round.
7. When no blocking finding remains, the implementing agent marks the pull request ready with `gh pr ready`. When one remains after the second round, the pull request stays a draft, and a comment lists the open findings for the owner to decide.
8. The section *Review rounds* of the pull request description links every round.

## Definition of done

A story is done when:

- its acceptance criteria are met and shown by tests;
- `make qa` passes and the `ci` check is green;
- user-visible text uses translation keys;
- the documentation is updated where behaviour or a convention changed;
- the review loop finished with no open blocking finding;
- the owner merged it.

A spike is done when, in addition, its finding is written down in Confluence, a decision is recorded, and a test pins the behaviour found.
