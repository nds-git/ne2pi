COMPOSE=docker-compose -f ./docker-compose.yaml

up:
	$(COMPOSE) up -d --build

down:
	$(COMPOSE) down

db-create:
	@docker exec common-postgres psql -U dima -d postgres -tAc "SELECT 1 FROM pg_database WHERE datname='elbrus'" | grep -q 1 || docker exec common-postgres createdb -U dima -O dima elbrus
