.PHONY: up down build test migrate fresh shell redis-cli pgsql-cli artisan composer

up:
	docker-compose up -d

down:
	docker-compose down

build:
	docker-compose build --no-cache

test:
	docker-compose exec app php artisan test

test-filter:
	docker-compose exec app php artisan test --filter=$(filter)

migrate:
	docker-compose exec app php artisan migrate --database=ais

fresh:
	docker-compose exec app php artisan migrate:fresh --database=ais

shell:
	docker-compose exec app bash

redis-cli:
	docker-compose exec redis redis-cli

pgsql-cli:
	docker-compose exec pgsql psql -U ais_user -d ais_database

artisan:
	docker-compose exec app php artisan $(cmd)

composer:
	docker-compose exec app composer $(cmd)

logs:
	docker-compose logs -f

horizon:
	docker-compose exec app php artisan horizon

queue-work:
	docker-compose exec app php artisan queue:work --queue=ais-analysis
