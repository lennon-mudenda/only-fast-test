APP_CONTAINER ?= app
QUEUE_CONTAINER ?= queue
SCHEDULER_CONTAINER ?= scheduler

DOCKER_COMPOSE ?= docker compose

# --------------------------
# Docker lifecycle
# --------------------------

up:
	$(DOCKER_COMPOSE) up -d
	docker exec -it $(APP_CONTAINER) php artisan migrate

down:
	$(DOCKER_COMPOSE) down

restart:
	$(DOCKER_COMPOSE) down && $(DOCKER_COMPOSE) up -d

build:
	$(DOCKER_COMPOSE) build --no-cache

logs:
	$(DOCKER_COMPOSE) logs -f

ps:
	$(DOCKER_COMPOSE) ps

fresh:
	$(DOCKER_COMPOSE) down -v
	$(DOCKER_COMPOSE) up -d --build

# --------------------------
# App shell
# --------------------------

sh:
	docker exec -it $(APP_CONTAINER) sh

# --------------------------
# Laravel setup
# --------------------------

install:
	docker exec -it $(APP_CONTAINER) composer install

key:
	docker exec -it $(APP_CONTAINER) php artisan key:generate

config-clear:
	docker exec -it $(APP_CONTAINER) php artisan config:clear

# --------------------------
# Database
# --------------------------

migrate:
	docker exec -it $(APP_CONTAINER) php artisan migrate

migrate-fresh:
	docker exec -it $(APP_CONTAINER) php artisan migrate:fresh

rollback:
	docker exec -it $(APP_CONTAINER) php artisan migrate:rollback

# --------------------------
# Queues
# --------------------------

queue:
	docker exec -it $(QUEUE_CONTAINER) php artisan horizon

queue-restart:
	docker exec -it $(APP_CONTAINER) php artisan horizon:terminate

failed-jobs:
	docker exec -it $(APP_CONTAINER) php artisan queue:failed

retry-jobs:
	docker exec -it $(APP_CONTAINER) php artisan queue:retry all

flush-jobs:
	docker exec -it $(APP_CONTAINER) php artisan queue:flush

# --------------------------
# Scheduler
# --------------------------

schedule:
	docker exec -it $(SCHEDULER_CONTAINER) php artisan schedule:work

schedule-run:
	docker exec -it $(APP_CONTAINER) php artisan schedule:run

# --------------------------
# Testing
# --------------------------

test:
	docker exec -it $(APP_CONTAINER) php artisan test

coverage:
	docker exec -it $(APP_CONTAINER) php artisan test --coverage



