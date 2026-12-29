.PHONY: build up dev down logs shell migrate fresh test security-gate lint types front-check front-build ci provision-owner provision-db-role

COMPOSE := docker compose
RUN_APP := $(COMPOSE) run --rm app
RUN_MIGRATE := $(COMPOSE) --profile ops run --rm migrate

build:
	$(COMPOSE) build

up:
	$(COMPOSE) up -d postgres app

dev:
	$(COMPOSE) --profile dev up -d

down:
	$(COMPOSE) --profile dev down

logs:
	$(COMPOSE) --profile dev logs -f

shell:
	$(RUN_APP) bash

migrate:
	$(RUN_MIGRATE) php artisan migrate

fresh:
	$(RUN_MIGRATE) php artisan migrate:fresh --seed

provision-db-role:
	$(COMPOSE) exec postgres sh /docker-entrypoint-initdb.d/02-provision-runtime-role.sh

security-gate:
	bash -c 'set -euo pipefail; set -a; source .env; set +a; $(COMPOSE) --profile ops run --rm -e DB_RUNTIME_USERNAME="$${DB_USERNAME}" -e DB_RUNTIME_PASSWORD="$${DB_PASSWORD}" migrate php artisan hyrly:verify-db-security && $(COMPOSE) --profile ops run --rm -e DB_RUNTIME_USERNAME="$${DB_USERNAME}" -e DB_RUNTIME_PASSWORD="$${DB_PASSWORD}" migrate php artisan test'

test:
	bash -c 'set -euo pipefail; set -a; source .env; set +a; $(COMPOSE) --profile ops run --rm -e DB_RUNTIME_USERNAME="$${DB_USERNAME}" -e DB_RUNTIME_PASSWORD="$${DB_PASSWORD}" migrate php artisan test'

lint:
	$(RUN_APP) ./vendor/bin/pint --test

types:
	$(RUN_APP) ./vendor/bin/phpstan analyse

front-check:
	$(RUN_APP) npm run check
	$(RUN_APP) npm run types:check

front-build:
	$(RUN_APP) npm run build

ci: lint types front-check security-gate

provision-owner:
	$(RUN_APP) php artisan hyrly:provision-platform-owner
