.DEFAULT_GOAL := help
MAKEFLAGS += --no-builtin-rules --no-print-directory
.SUFFIXES:

COMPOSE := docker compose
# The PHP service containers run as the user of this machine.
export HOST_UID := $(shell id -u)
export HOST_GID := $(shell id -g)
ALL_PROFILES := --profile '*'
KNOWN_PROFILES := core events authz temporal obs

# Every host is also a network alias of traefik in compose.yaml.
DEV_DOMAIN := gm.localtest.me
DEV_HOSTS := app api auth grafana kafka temporal mail oidc traefik
ROOT_CA := docker/certs/rootCA.pem

FRANKENPHP_CHECK := docker/frankenphp/check-image.sh
EDGE_COMPOSE := $(COMPOSE) --file compose.yaml --file docker/traefik/compose.check.yaml --profile core --profile obs
INFRA_COMPOSE := $(COMPOSE) --progress quiet --file compose.yaml --file docker/frankenphp/compose.check.yaml --profile core
AUTHENTIK_COMPOSE := $(COMPOSE) --progress quiet --file compose.yaml --file docker/authentik/compose.check.yaml --profile core
LOGIN_COMPOSE := $(COMPOSE) --progress quiet --file compose.yaml --file tests/login/compose.yaml --profile core
# The provider profiles of make test-conformance, in tests/conformance/profiles; the first is the one of .env.dist.
CONFORMANCE_PROFILES := authentik hydra
# make test-authentik marks this built-in blueprint as failed before it recreates authentik-init.
FAILED_BLUEPRINT := system/providers-oauth2.yaml
# tokens=write, events=write: the check writes its fixtures as the user of this machine.
TOKEN_FIXTURES = $(if $(tokens),--user "$$(id -u):$$(id -g)" --volume "$(CURDIR)/docker/authentik/tokens:/docker/authentik/tokens")
EVENT_FIXTURES = $(if $(events),--user "$$(id -u):$$(id -g)" --volume "$(CURDIR)/docker/authentik/events:/docker/authentik/events")

QA_RUN = $(COMPOSE) --progress quiet $(ALL_PROFILES) run --rm --no-deps --build --quiet-build \
	--user "$$(id -u):$$(id -g)" --volume "$(CURDIR):$(CURDIR)" --workdir "$(CURDIR)" \
	$(if $(suite),--env QA_SUITE=$(suite)) qa
QA_PROJECTS = $(addprefix apps/,$(service)) $(addprefix packages/,$(package)) $(if $(path),"$(path)")
# PostgreSQL and Valkey for the integration tests, unless only the unit suite runs.
QA_DATABASE = $(if $(filter unit,$(suite)),,$(COMPOSE) --progress quiet --profile core up --detach --wait postgres postgres-init valkey || { sh docker/init-logs.sh postgres-init; exit 1; })
# The same with OpenFGA, for make test and make qa.
QA_SERVICES = $(if $(filter unit,$(suite)),,$(COMPOSE) --progress quiet --profile core --profile authz up --detach --wait postgres postgres-init valkey openfga || { sh docker/init-logs.sh postgres-init; exit 1; })
SERVICE_CHECK := tests/template/check-new-service.sh
BUILD = sh tools/build $(if $(target),--target=$(target)) $(if $(cache),--cache=$(cache))
# The fga CLI as the user of this machine, with OpenFGA unless --no-deps follows; model=<dir> replaces contracts/authz.
FGA_RUN = mkdir -p var/openfga && $(COMPOSE) --progress quiet --profile authz run --rm --build --quiet-build \
	$(if $(model),--volume "$(abspath $(model)):/contracts/authz:ro")
# The store and the model of contracts/authz in the OpenFGA of the Compose project, as make fga-apply writes them.
FGA_APPLY = $(MAKE) fga-apply model=

profiles ?=
service ?=
name ?=
package ?=
path ?=
suite ?=
db ?=
role ?= app
follow ?= 1
tail ?= 100
mkcert ?= auto
target ?=
cache ?=
base ?=
head ?= HEAD
branch ?=
tokens ?=
events ?=
provider ?=
grep ?=
catalog ?=
model ?=
histories ?=
workflow ?=

##@ Environment

.PHONY: help
help: ## List the available targets
	@awk 'BEGIN { FS = ":.*## "; printf "Usage: make <target> [variable=value ...]\n" } \
		/^##@ / { printf "\n%s\n", substr($$0, 5) } \
		/^[a-zA-Z0-9_-]+:.*## / { printf "  %-16s %s\n", $$1, $$2 }' $(MAKEFILE_LIST)
	@printf '\nProfiles: %s\n' '$(KNOWN_PROFILES)'

.PHONY: certs
certs: .env ## Create the certificate of *.gm.localtest.me and restart the running containers; mkcert=host|container
	@sh docker/mkcert/certs.sh $(DEV_DOMAIN) $(mkcert)
	@running=$$($(COMPOSE) $(ALL_PROFILES) ps --services --status running) || exit 1; \
	if [ -n "$$running" ]; then $(COMPOSE) $(ALL_PROFILES) restart $$running; fi

.PHONY: doctor
doctor: .env ## Check Docker, name resolution, ports 80 and 443, certificate trust and that COMPOSE_PROFILES starts authz with identity and audit, and temporal with identity
	@sh docker/doctor.sh $(DEV_DOMAIN) $(DEV_HOSTS)

.PHONY: up
up: .env $(ROOT_CA) ## Start the stack, with authz the OpenFGA store and model first, and apply the migrations of its services; refuses profiles that start identity or audit without authz and warns of identity without temporal; profiles="core events authz temporal" overrides COMPOSE_PROFILES from .env
	$(if $(filter-out $(KNOWN_PROFILES),$(profiles)),$(error Unknown profile "$(filter-out $(KNOWN_PROFILES),$(profiles))". Known profiles: $(KNOWN_PROFILES)))
	@sh docker/require-authz.sh $(profiles) >/dev/null
	@sh docker/require-temporal.sh $(profiles) >/dev/null || [ $$? -eq 1 ]
	@$(QA_RUN) tools/qa install
	@if $(COMPOSE) $(addprefix --profile ,$(profiles)) config --services | grep -qx openfga; then \
		$(FGA_APPLY) || exit 1; \
	fi
	$(COMPOSE) $(addprefix --profile ,$(profiles)) up --detach --wait --remove-orphans || { sh docker/init-logs.sh postgres-init authentik-init kafka-init; exit 1; }
	@init=$$($(COMPOSE) $(addprefix --profile ,$(profiles)) config --services | grep -xE 'postgres-init|authentik-init|kafka-init'); \
	if [ -n "$$init" ]; then \
		$(COMPOSE) $(addprefix --profile ,$(profiles)) up --detach --wait --no-deps --force-recreate $$init \
			|| { sh docker/init-logs.sh $$init; exit 1; }; \
	fi
	@services=$$($(COMPOSE) $(addprefix --profile ,$(profiles)) config --services | sed -n 's/-migrate$$//p'); \
	for service in $$services; do \
		[ -f "apps/$$service/compose.yaml" ] || continue; \
		echo "Migrating $$service"; \
		$(COMPOSE) --progress quiet $(addprefix --profile ,$(profiles)) run --rm --no-deps $$service-migrate \
			doctrine:migrations:migrate --no-interaction --allow-no-migration || exit 1; \
	done

.PHONY: down
down: .env ## Stop and remove the containers of every profile; volumes are kept
	$(COMPOSE) $(ALL_PROFILES) down --remove-orphans

.PHONY: reset
reset: .env ## Remove the containers and volumes of every profile; all local data is lost
	$(COMPOSE) $(ALL_PROFILES) down --volumes --remove-orphans

.PHONY: ps
ps: .env ## Show the containers of the stack
	$(COMPOSE) $(ALL_PROFILES) ps

.PHONY: logs
logs: .env ## Follow the logs of every service or of service=<name>; follow=0 prints and exits
	$(COMPOSE) $(ALL_PROFILES) logs --tail=$(tail) $(if $(filter 0,$(follow)),,--follow) $(service)

.PHONY: sh
sh: .env ## Open a shell in a running container: make sh service=<name>
	$(if $(service),,$(error Usage: make sh service=<name>))
	$(COMPOSE) $(ALL_PROFILES) exec $(service) sh

.PHONY: psql
psql: .env ## Open psql as the superuser, or in db=<database> as role=app|owner|system (app by default)
	$(if $(filter-out owner app system,$(role)),$(error Unknown role "$(role)". Roles: owner app system))
	$(if $(and $(filter command line,$(origin role)),$(if $(db),,1)),$(error role= needs db=<database>))
	$(COMPOSE) $(ALL_PROFILES) exec postgres psql \
		--username=$(if $(db),$(patsubst %_test,%,$(db))_$(role),postgres) --dbname=$(or $(db),postgres)

.PHONY: build
build: .env ## Build the images of every service or of service=<name>; target=prod builds the prod images of the apps; cache=gha reads the GitHub Actions cache, cache=gha-write also writes it
	$(if $(filter-out prod,$(target)),$(error Unknown target "$(target)". Targets: prod))
	$(if $(filter-out gha gha-write,$(cache)),$(error Unknown cache "$(cache)". Caches: gha gha-write))
	@$(BUILD) $(service)

.PHONY: composer-cache
composer-cache: .env ## Install the Composer dependencies of the apps, the packages, the QA tools, templates/service and tests/e2e, which fills var/qa/composer/cache, the Composer cache that CI saves
	@$(QA_RUN) tools/qa install $(patsubst %/,%,$(dir $(wildcard apps/*/composer.lock packages/*/composer.lock tools/*/composer.lock templates/service/composer.lock tests/e2e/composer.lock)))

##@ Services

.PHONY: new-service
new-service: .env ## Generate apps/<name> from templates/service: make new-service name=<name>
	$(if $(name),,$(error Usage: make new-service name=<name>))
	@$(QA_RUN) tools/new-service $(name)

.PHONY: migrate
migrate: .env ## Apply the migrations of service=<name> as its owner role, in a one-off container
	$(if $(service),,$(error Usage: make migrate service=<name>))
	@$(QA_RUN) tools/qa install apps/$(service)
	$(COMPOSE) --profile core run --rm --build $(service)-migrate doctrine:migrations:migrate --no-interaction --allow-no-migration

.PHONY: migrate-diff
migrate-diff: .env ## Generate a migration of service=<name> from its mapping, as its owner role
	$(if $(service),,$(error Usage: make migrate-diff service=<name>))
	@$(QA_RUN) tools/qa install apps/$(service)
	$(COMPOSE) --profile core run --rm --build $(service)-migrate doctrine:migrations:diff --no-interaction --formatted

.PHONY: topics
topics: .env ## Apply the topic catalog, or the one at catalog=<path>, to the running Kafka broker
	@sh docker/kafka/topics.sh "$(or $(catalog),contracts/events/topics.csv)"

.PHONY: fga-apply
fga-apply: .env ## Start OpenFGA, create its store unless it exists and write the model of contracts/authz, or of model=<dir>, unless it is the latest; writes the ids for the services to var/openfga/<project>.env
	@$(FGA_RUN) fga sh /docker/openfga/apply.sh

.PHONY: fga-test
fga-test: .env ## Run the model tests of contracts/authz, or of model=<dir>, then require a true and a false Check assertion of every relation, every mutant of the model to fail the tests and model.json to be the JSON of the model
	@$(FGA_RUN) --no-deps fga sh /docker/openfga/test.sh

.PHONY: fga-model
fga-model: .env ## Write contracts/authz/model.json, or the model.json of model=<dir>, the JSON of the model that the PHP tests read, from fga.mod
	@$(FGA_RUN) --no-deps --volume "$(abspath $(or $(model),contracts/authz)):/model" fga sh /docker/openfga/model.sh /model

.PHONY: openapi
openapi: .env ## Export the OpenAPI document of every app with API Platform, or of service=<name>, to contracts/openapi/<name>.json
	@$(QA_RUN) tools/openapi $(addprefix apps/,$(service))

.PHONY: record-history
record-history: .env ## Record the history of a closed run of the running Temporal for make test-workflow-replay as contracts/temporal/<service>/<workflow type>/<name>.json; workflow=<workflow id> name=<path of the workflow, such as completed or failed>
	$(if $(workflow),,$(error Name the run: make record-history workflow=<workflow id> name=<path>))
	$(if $(name),,$(error Name the path of the workflow: make record-history workflow=<workflow id> name=<path>, such as completed or failed))
	@tools/record-history "$(workflow)" "$(name)"

##@ Quality

.PHONY: lint
lint: .env ## Check PHP with PHP-CS-Fixer and Rector and shell scripts with ShellCheck; service=, package= or path= limit it
	@$(QA_RUN) tools/qa lint $(QA_PROJECTS)

.PHONY: fix
fix: .env ## Apply the Rector and PHP-CS-Fixer changes; service=, package= or path= limit it to one project
	@$(QA_RUN) tools/qa fix $(QA_PROJECTS)

.PHONY: stan
stan: .env ## Run PHPStan with the architecture tests; service=, package= or path= limit it to one project
	@$(QA_RUN) tools/qa stan $(QA_PROJECTS)

.PHONY: deptrac
deptrac: .env ## Check the layer rules with Deptrac; service=, package= or path= limit it to one project
	@$(QA_RUN) tools/qa deptrac $(QA_PROJECTS)

.PHONY: lint-translations
lint-translations: .env ## Check the ICU messages, the translation keys and the hard-coded text of every app with translations; service=, package= or path= limit it to one project
	@$(QA_RUN) tools/qa lint-translations $(QA_PROJECTS)

.PHONY: shellcheck
shellcheck: .env ## Check every shell script of the repository with ShellCheck
	@$(QA_RUN) tools/qa shellcheck

.PHONY: composer-audit
composer-audit: .env ## Check every lockfile, or that of service=, package= or path=, for security advisories of Packagist; the fixtures of tests/qa are left out
	@$(QA_RUN) tools/qa composer-audit $(QA_PROJECTS)

.PHONY: test
test: .env ## Run PHPUnit, starting PostgreSQL, Valkey and OpenFGA first; suite=unit|integration picks one suite, service=, package= or path= one project
	@$(QA_SERVICES)
	@$(QA_RUN) tools/qa test $(QA_PROJECTS)

.PHONY: qa
qa: .env ## Run lint, stan, deptrac, lint-translations and test, PostgreSQL, Valkey and OpenFGA started first; all of them run, and qa fails when one of them fails
	@$(QA_SERVICES)
	@$(QA_RUN) tools/qa qa $(QA_PROJECTS)

##@ Tests

.PHONY: test-images
test-images: .env ## Build the FrankenPHP base images and check their extensions and setup
	@$(BUILD) frankenphp-dev frankenphp-prod
	@status=0; for target in dev prod; do \
		echo "$(COMPOSE) $(ALL_PROFILES) run --rm --no-deps -T --entrypoint sh frankenphp-$$target -s $$target < $(FRANKENPHP_CHECK)"; \
		$(COMPOSE) $(ALL_PROFILES) run --rm --no-deps -T --entrypoint sh frankenphp-$$target -s $$target < $(FRANKENPHP_CHECK) || status=1; \
	done; exit $$status

.PHONY: test-build-cache
test-build-cache: .env ## Fill a cache from this machine's builder and again on a fresh Docker Engine of the runners' version, then build the qa image and the published images from it twice, each time on another fresh engine, and fail when a step after a base image runs again; cache=gha fills the builder from the GitHub Actions cache first
	$(if $(filter-out gha,$(cache)),$(error Unknown cache "$(cache)". Caches: gha))
	@sh tests/build-cache/check.sh $(if $(cache),--cache=$(cache))

.PHONY: test-edge
test-edge: .env $(ROOT_CA) ## Check name resolution and certificate trust through Traefik, from a container and from the host, and the limit of one client: 429 over it, whatever X-Forwarded-For it sends, while another client is served
	@status=0; \
	if $(EDGE_COMPOSE) up --detach --wait --build --quiet-build traefik edge-check edge-client otel-collector victoria-metrics; then \
		$(EDGE_COMPOSE) exec -T edge-check sh -s $(DEV_DOMAIN) $(DEV_HOSTS) < docker/traefik/check-edge.sh || status=1; \
		sh docker/traefik/check-host.sh $(DEV_DOMAIN) $(ROOT_CA) || status=1; \
		sh docker/traefik/check-limit.sh $(DEV_DOMAIN) || status=1; \
	else \
		status=1; \
	fi; \
	sh docker/check-doctor.sh $(DEV_HOSTS) || status=1; \
	$(EDGE_COMPOSE) rm --stop --force edge-check edge-client; \
	exit $$status

.PHONY: test-kafka
test-kafka: .env ## Check the topics kafka-init creates and restores, topic updates, message delivery and Kafbat UI in a private events stack
	@sh tests/kafka/check.sh

.PHONY: test-authz
test-authz: .env ## Check OpenFGA in a private stack: the authz profile alone and healthy, the store and model of make fga-apply in the environment of identity and audit, no second store or model when it runs again, a changed model, a Check of the stored model, a restart, and make fga-test failing for a changed relation, a relation without assertions, a part no test needs and a stale model.json
	@sh tests/authz/check.sh

.PHONY: test-temporal
test-temporal: .env $(ROOT_CA) ## Check Temporal in a private stack: the temporal profile without core, the hello workflow of identity-worker with its retry, replay, stop, reload and a restart, and the prod image of the worker; the first build of ext-grpc takes several minutes; cache=gha reads the GitHub Actions cache
	$(if $(filter-out gha,$(cache)),$(error Unknown cache "$(cache)". Caches: gha))
	@$(QA_RUN) tools/qa install apps/identity apps/audit
	@sh tests/temporal/check.sh $(if $(cache),--cache=$(cache))

.PHONY: test-workflow-start
test-workflow-start: .env $(ROOT_CA) ## Check in a private stack, after the unit tests of its alerts, how identity-starter starts the workflows that commands ask for: none for a handler that throws, one execution for repeated starts and after a kill between the start and the removal, the activity in the trace of the command, the events published while Temporal is away, and a refused start that waits alone
	@$(QA_RUN) tools/qa install apps/identity packages/platform-temporal
	@sh tests/workflow-start/check.sh

.PHONY: test-tenant-provisioning
test-tenant-provisioning: .env $(ROOT_CA) ## Check in a private stack how the workflow of identity provisions the tenant of a sign-up: active with its owner, its default roles and their access and its events only then, undone to a failed tenant with nothing left when the default roles fail for good, started again by an operator, waiting for an OpenFGA that is away, and undone when it is cancelled; and the trace, the metrics and the log lines of each run, also without the Collector; histories=write records its runs in contracts/temporal
	$(if $(filter-out write,$(histories)),$(error Unknown histories "$(histories)". Values: write))
	@$(QA_RUN) tools/qa install apps/identity
	@sh tests/tenant-provisioning/check.sh $(if $(histories),--histories=$(histories))

.PHONY: test-tenant-lifecycle
test-tenant-lifecycle: .env $(ROOT_CA) ## Check in a private stack how the workflows of identity suspend, resume and delete a tenant: without a tuple soon after the suspension, also after the projector and the reconcile ran, and with every tuple back after the resumption, with a step that fails until its cause is gone, a worker that dies before it answers, an OpenFGA that is away and runs that another one replaces; a deletion that gives the tenant back before the point of no return, goes on past it while the step of audit fails, and leaves no row and no tuple but the audit log; histories=write records its runs in contracts/temporal
	$(if $(filter-out write,$(histories)),$(error Unknown histories "$(histories)". Values: write))
	@$(QA_RUN) tools/qa install apps/identity apps/audit
	@sh tests/tenant-lifecycle/check.sh $(if $(histories),--histories=$(histories))

.PHONY: test-workflow-replay
test-workflow-replay: .env $(ROOT_CA) ## Replay the recorded histories of contracts/temporal against the workflows of every service with a worker, against a throwaway development server of Temporal, require a history of each workflow and of each activity, and check with a workflow of its own that two swapped activities, but not the same change behind a version, and a workflow without a history fail
	@$(QA_RUN) tools/qa install $(patsubst %/.rr.yaml,%,$(wildcard apps/*/.rr.yaml))
	@sh tests/workflow-replay/check.sh

.PHONY: test-relay
test-relay: .env ## Check the outbox relay in a private stack after the unit tests of its alerts: one leader of two and the takeover after a kill, the order of each aggregate, a late commit, an event as long as the emitter's limit, a stopped broker, the lag, its alert and the error line of librdkafka meanwhile, the alert clearing after a replaced relay, a kill between produce and mark, SIGTERM with deliveries outstanding, PostgreSQL stopped for 30 s, logged once at its loss and once at its return, the leader alert with every relay killed, and only JSON lines, those of librdkafka included
	@$(QA_RUN) tools/qa install packages/platform-messaging
	@sh tests/relay/check.sh

.PHONY: test-consumer
test-consumer: .env ## Check the event consumer in a private stack after the unit tests of its alerts: once per event in its tenant and trace, a duplicate, a retry the later records wait for, another tenant refused, dead letters and their alert, a killed member, SIGTERM with a record in process, max.poll.interval.ms, inbox pruning, metrics, a record retried 150 times with its stall alert and its span, a stopped broker logged at error, a stopped Collector logged at error by the OpenTelemetry SDK, and only JSON lines, those of librdkafka and of the OpenTelemetry SDK included
	@$(QA_RUN) tools/qa install packages/platform-messaging
	@sh tests/consumer/check.sh

.PHONY: test-identity-events
test-identity-events: .env $(ROOT_CA) ## Check the events of identity from the API to a consumer, with OpenFGA: an organization and a tenant created as alice, their events published by a relay killed before it marks them and again by identity-relay, each handled once by a consumer in the trace of its request, and an invitation that reaches Mailpit
	@$(QA_RUN) tools/qa install apps/identity apps/notification packages/platform-messaging
	@$(FGA_APPLY)
	@sh tests/identity-events/check.sh

.PHONY: test-audit-consumer
test-audit-consumer: .env $(ROOT_CA) ## Check audit-consumer in a private stack: it waits for the migrations, one entry per audit event in its tenant and trace, a delivery again, also after the inbox forgot it, dead letters of invalid records and of a month without a partition, their replay by audit-replay once the partition job created the month, PostgreSQL stopped, logged once at its loss and once at its return, and the order afterwards, and the metrics of both
	@$(QA_RUN) tools/qa install apps/audit
	@sh tests/audit-consumer/check.sh

.PHONY: test-notification
test-notification: .env $(ROOT_CA) ## Check notification in a private stack: one email with its link per command, none for a delivery again, dead letters of a command that fails its schema, of an expired invitation and of an email the mail server refuses, the mail server stopped, only health endpoints, and no link or address in a log, a trace or a dead-letter header
	@$(QA_RUN) tools/qa install apps/notification
	@sh tests/notification/check.sh

.PHONY: test-audit-partitions
test-audit-partitions: .env $(ROOT_CA) ## Check audit-partitions in a private stack: its silence alert, the wait for the migrations, the months ahead created, recorded and logged, its metrics, and the alert of a missing next month firing after a dry run and clearing after a run
	@$(QA_RUN) tools/qa install apps/audit
	@sh tests/audit-partitions/check.sh

.PHONY: test-events
test-events: .env ## Check event contracts, examples, AsyncAPI and compatibility with base= (default: merge base with origin/main), then run the messaging tests with PostgreSQL
	@sh tests/events/check.sh "$(base)"
	@$(QA_DATABASE)
	@$(QA_RUN) tools/qa install packages/platform-messaging
	@$(QA_RUN) sh -ec 'cd packages/platform-messaging && php vendor/bin/phpunit'

.PHONY: test-kafka-client
test-kafka-client: .env ## Compare direct rdkafka and Messenger delivery, retries and shutdown in a private Kafka stack
	@sh tests/kafka-client/run.sh

.PHONY: test-infra
test-infra: .env $(ROOT_CA) ## Check the databases and roles, PostgreSQL, Valkey and Mailpit from a service container, and the error make test prints for a failing postgres-init
	@status=0; \
	if $(COMPOSE) --profile core up --detach --wait traefik postgres postgres-init valkey mailpit; then \
		$(INFRA_COMPOSE) run --rm --no-deps -T postgres-init sh /docker/postgres/check-roles.sh || status=1; \
		$(INFRA_COMPOSE) run --rm --no-deps --build --quiet-build -T client-check php < docker/frankenphp/check-clients.php || status=1; \
		sh docker/check-init-logs.sh || status=1; \
	else \
		sh docker/init-logs.sh postgres-init; \
		status=1; \
	fi; \
	exit $$status

.PHONY: test-authentik
test-authentik: .env $(ROOT_CA) ## Start authentik, mark a built-in blueprint as failed for authentik-init to apply again, then check its discovery document, blueprints, worker, test users, token profile and authentication events from a service container and from the host; tokens=write and events=write rewrite the fixtures
	$(if $(filter-out write,$(tokens)),$(error tokens= takes only write))
	$(if $(filter-out write,$(events)),$(error events= takes only write))
	@status=0; \
	if $(COMPOSE) --profile core up --detach --wait authentik-init \
		&& $(COMPOSE) --profile core exec -T authentik-postgres psql --quiet --no-psqlrc --username=authentik --dbname=authentik \
			-v ON_ERROR_STOP=1 -c "UPDATE authentik_blueprints_blueprintinstance SET status = 'error' WHERE path = '$(FAILED_BLUEPRINT)'" \
		&& $(COMPOSE) --profile core up --detach --wait --no-deps --force-recreate authentik-init; then \
		$(AUTHENTIK_COMPOSE) run --rm --no-deps --build --quiet-build -T authentik-check php /docker/authentik/check-authentik.php || status=1; \
		$(AUTHENTIK_COMPOSE) run --rm --no-deps -T $(TOKEN_FIXTURES) authentik-check php /docker/authentik/check-tokens.php $(if $(tokens),--write) || status=1; \
		$(AUTHENTIK_COMPOSE) run --rm --no-deps -T $(EVENT_FIXTURES) authentik-check php /docker/authentik/check-events.php $(if $(events),--write) || status=1; \
		sh docker/authentik/check-host.sh $(DEV_DOMAIN) $(ROOT_CA) $(FAILED_BLUEPRINT) || status=1; \
	else \
		sh docker/init-logs.sh authentik-init; \
		status=1; \
	fi; \
	exit $$status

.PHONY: test-login
test-login: .env $(ROOT_CA) ## Start web and identity with OpenFGA, then sign in to web as alice through Traefik and authentik and check the cookie, Valkey, the login hook web calls, the name of identity on the landing page, also after renaming her, and a new login when identity refuses her token
	@$(QA_RUN) tools/qa install apps/web apps/identity
	@$(FGA_APPLY)
	@status=0; \
	if $(COMPOSE) --profile core up --detach --wait web identity \
		&& $(COMPOSE) --profile core run --rm --no-deps identity-migrate doctrine:migrations:migrate --no-interaction --allow-no-migration --quiet; then \
		$(LOGIN_COMPOSE) run --rm --no-deps --build --quiet-build -T login-check php /tests/login/check-login.php || status=1; \
	else \
		sh docker/init-logs.sh postgres-init authentik-init; \
		status=1; \
	fi; \
	exit $$status

.PHONY: test-e2e
test-e2e: .env $(ROOT_CA) ## Start web, identity and audit with OpenFGA, the relay of identity, Kafka, the audit consumer, the consumer of notification and Grafana, then run the browser end-to-end suite of tests/e2e in its container; after it passed, require the vertical slice test to fail on the missing audit entry while the audit consumer is stopped and to pass again once it is back; grep=<pattern> runs the matching tests only; failed tests leave their artifacts in var/e2e, a failed run the logs of its containers in var/e2e/logs; cell=<file> starts nothing and runs the vertical slice test against a deployed cell, with the runner settings of the file, lines such as APP_URL=<url>, and PROVIDER_API_TOKEN from the environment
	$(if $(cell),$(if $(wildcard $(cell)),,$(error No runner settings in $(cell))))
	@$(QA_RUN) tools/qa install $(if $(cell),,apps/web apps/identity apps/audit apps/notification) tests/e2e
	@$(if $(cell),,$(FGA_APPLY))
	@mkdir -p var/e2e
	@$(if $(cell),E2E_CELL='$(cell)' )sh tests/e2e/check.sh $(if $(grep),'$(grep)')

.PHONY: test-obs
test-obs: .env $(ROOT_CA) ## Start web and identity with OpenFGA and the obs profile, check that the start log of the Collector names no deprecation, then check the data sources of Grafana, one trace across web and identity for a login with its log lines and without a token in either, the link from a log line to its trace, the JSON lines on the standard output, the logs and metrics paths of the Collector, the checks that requests to several worker threads of identity count in one series, the recording rules over them with their unit tests, consecutive requests of two users on one worker thread of web, the time the SDK adds to a request of web and of identity, and thousands of requests on that thread while web exports to a Collector without the backends of obs: no refused export, no failed export of the SDK and no slower request
	@$(QA_RUN) tools/qa install apps/web apps/identity
	@$(FGA_APPLY)
	@sh tests/obs/check-obs.sh

.PHONY: test-conformance
test-conformance: .env $(ROOT_CA) ## Start web, identity and audit with OpenFGA and the mock OIDC provider, then for each provider profile switch the three by their environment and check the login of alice through web, GET /v1/me of identity and the audit log of her tenant at audit with her access token, the 403 of audit for a tenant that is not hers, and their refusal of it once expired, of another issuer or client and of another provider; provider=<name> checks one profile
	$(if $(filter-out $(CONFORMANCE_PROFILES),$(provider)),$(error Unknown provider "$(provider)". Profiles: $(CONFORMANCE_PROFILES)))
	@$(QA_RUN) tools/qa install apps/web apps/identity apps/audit
	@$(FGA_APPLY)
	@sh tests/conformance/check-conformance.sh $(or $(provider),$(CONFORMANCE_PROFILES))

.PHONY: test-rls
test-rls: .env $(ROOT_CA) ## Migrate every database service or service=<name> on fresh PostgreSQL and check tenant policies and keys
	@$(QA_RUN) tools/qa install $(addprefix apps/,$(service))
	@sh tests/rls/check.sh "$(service)"

.PHONY: bench-authz
bench-authz: .env ## Measure Check and BatchCheck of platform-authz from a FrankenPHP worker, with and without connection reuse and the caches of OpenFGA, how long a check keeps its answer after a write and how soon it fails without OpenFGA, in a private stack; iterations=<n> per variant. Manual only
	@$(QA_RUN) tools/qa install packages/platform-authz
	@sh tests/authz-bench/bench.sh $(iterations)

.PHONY: spike-istio-ambient
spike-istio-ambient: ## Build a throwaway K3s cluster of three virtual machines with the Cilium values of a cluster configured like ours, install Istio ambient and check what the Service Mesh page records of both, Traefik, the network and authorization policies and the rollback; everything runs in one container, which it removes on exit. Needs /dev/kvm and 13 GB of memory. Manual only
	@sh tests/istio-ambient/run.sh

.PHONY: test-isolation
test-isolation: .env $(ROOT_CA) ## Start identity with OpenFGA, PgBouncer in transaction mode and two identity services of few workers, one connected directly and one through the pooler, then let k6 send the requests of two tenants to both at once and check that neither reads or writes the rows of the other, also when requests die mid-transaction, and that each mutant of the tenant reset, the setting and the entity manager fails the check
	@$(QA_RUN) tools/qa install apps/identity
	@$(FGA_APPLY)
	@sh tests/isolation/check-isolation.sh

.PHONY: test-assets
test-assets: .env $(ROOT_CA) ## Check that no Node.js project exists, start web-assets and web, then check the stylesheet of the demo page, a new utility in a template reaching it without a command, two theme tokens and every rule that reads them, and the compiled, versioned assets of the prod image of web without the Tailwind binary
	@$(QA_RUN) tools/qa install apps/web
	@sh tests/assets/check-assets.sh $(if $(cache),--cache=$(cache))

.PHONY: test-qa
test-qa: .env ## Check the QA toolchain against the passing and failing fixtures in tests/qa
	@$(QA_RUN) sh tests/qa/check-qa.sh

.PHONY: test-databases
test-databases: .env ## Install the chart with Argo CD and CloudNativePG in a throwaway K3s container and check the cell without Kafka: the roles and their privileges, the audit log and row-level security as the app role, the leader lock and the standby, OpenFGA and Temporal with their clients and the bootstrap, a sync without changes, a new Temporal chart, a pending and a failing migration, and a backup restored to a point in time; cache=gha reads the GitHub Actions cache
	$(if $(filter-out gha,$(cache)),$(error Unknown cache "$(cache)". Caches: gha))
	@$(MAKE) --no-print-directory build service="identity audit notification identity-worker audit-worker cell-bootstrap" target=prod cache=$(cache)
	@sh tests/databases/check.sh

.PHONY: test-chart
test-chart: ## Lint the chart of deploy/charts with Helm of Argo CD's version and the values of its pooled and dedicated example, validate its manifests in every mode of its routes and dependencies against their schemas, and check its routes, dependencies, processes, topics, alerts, database roles, sync order, certificate, container security, the start of its Collector without a deprecation and the values it refuses
	@sh tests/chart/check.sh

.PHONY: publish-images
publish-images: .env ## Build the prod images of web, identity, audit and notification, of the Temporal workers identity-worker and audit-worker and of cell-bootstrap and push them as <registry>/<name>:<tag>; registry= and tag= are required, the registry needs a docker login, and cache=gha or cache=gha-write works on a runner only
	$(if $(registry),,$(error registry= is required, such as ghcr.io/gardenmanager))
	$(if $(tag),,$(error tag= is required, such as the commit of main))
	@sh tools/publish-images $(if $(cache),--cache=$(cache)) '$(registry)' '$(tag)'

.PHONY: test-ci
test-ci: .env ## Check tools/affected, tools/check-conventions and tools/check-neutrality, which CI runs, against the cases in tests/ci, and the bake definition of tools/build without building
	@status=0; \
	sh tests/ci/check-affected.sh || status=1; \
	sh tests/ci/check-conventions.sh || status=1; \
	sh tests/ci/check-neutrality.sh || status=1; \
	sh tests/ci/check-build.sh || status=1; \
	exit $$status

.PHONY: conventions
conventions: ## Check the branch name and the commits since base=<revision> against the naming rules; base defaults to where HEAD left origin/main
	@sh tools/check-conventions "$(or $(base),$$(git merge-base origin/main HEAD))" "$(head)" $(if $(branch),"$(branch)")

.PHONY: neutrality
neutrality: ## Check that no code of the apps, the packages and the service template names an OIDC provider or its host
	@sh tools/check-neutrality

.PHONY: affected
affected: ## List the projects and checks CI runs for the changes since base=<revision>, by default where HEAD left origin/main; base=all for every one
	@sh tools/affected $(if $(filter all,$(base)),--all,$(or $(base),"$$(git merge-base origin/main HEAD)"))

.PHONY: test-new-service
test-new-service: .env $(ROOT_CA) ## Generate a throwaway service, check it from the generator to the running container, and remove it
	@sh $(SERVICE_CHECK) $(DEV_DOMAIN) $(ROOT_CA)

$(ROOT_CA):
	@sh docker/mkcert/certs.sh $(DEV_DOMAIN) $(mkcert)

.env:
	@cp .env.dist .env
	@echo "Created .env from .env.dist"
