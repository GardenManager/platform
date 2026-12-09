# Garden Manager: the single entry point to the local environment.
#
# Everything runs in Docker. This file needs Docker with the Compose plugin,
# Make and a POSIX shell on the host, and nothing else.
#
# A target is listed by `make help` when it carries a `## description`;
# `##@ Name` starts a group in that listing.

.DEFAULT_GOAL := help
MAKEFLAGS += --no-builtin-rules --no-print-directory
.SUFFIXES:

COMPOSE := docker compose
# Selects every service whatever its profile, for targets that act on whatever is running.
ALL_PROFILES := --profile '*'
KNOWN_PROFILES := core events authz temporal obs

# Variables given on the command line, as in `make up profiles="core events"`.
profiles ?=
service ?=
follow ?= 1
tail ?= 100

##@ Environment

.PHONY: help
help: ## List the available targets
	@awk 'BEGIN { FS = ":.*## "; printf "Usage: make <target> [variable=value ...]\n" } \
		/^##@ / { printf "\n%s\n", substr($$0, 5) } \
		/^[a-zA-Z0-9_-]+:.*## / { printf "  %-8s %s\n", $$1, $$2 }' $(MAKEFILE_LIST)
	@printf '\nProfiles: %s\n' '$(KNOWN_PROFILES)'

.PHONY: up
up: .env ## Start the stack; profiles="core events" overrides COMPOSE_PROFILES from .env
	$(if $(filter-out $(KNOWN_PROFILES),$(profiles)),$(error Unknown profile "$(filter-out $(KNOWN_PROFILES),$(profiles))". Known profiles: $(KNOWN_PROFILES)))
	$(COMPOSE) $(addprefix --profile ,$(profiles)) up --detach --wait --remove-orphans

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

.PHONY: build
build: .env ## Build the images of every service or of service=<name>
	$(COMPOSE) $(ALL_PROFILES) build $(service)

# Not a prerequisite on .env.dist: a later change to the defaults must not
# overwrite local settings.
.env:
	@cp .env.dist .env
	@echo "Created .env from .env.dist"
