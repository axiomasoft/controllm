.PHONY: lint lint-check analyse refactor-check gate php-api error-codes config-schema contracts test test-pg test-all coverage quality

lint:
	./bin/php84 vendor/bin/pint

lint-check:
	./bin/php84 vendor/bin/pint --test

analyse:
	./bin/php84 env DB_CONNECTION=pgsql vendor/bin/phpstan analyse --memory-limit=1G --no-progress

refactor-check:
	./bin/php84 vendor/bin/rector process --dry-run

gate:
	./bin/php84 vendor/bin/packman gate

php-api:
	./bin/php84 vendor/bin/packman php-api --check

error-codes:
	./bin/php84 vendor/bin/packman error-codes --check

config-schema:
	./bin/php84 vendor/bin/packman config-schema --check

contracts: gate php-api error-codes config-schema

test:
	./bin/php84 vendor/bin/pest --exclude-group=pg --exclude-group=docker-rig

test-pg:
	./bin/php84 vendor/bin/pest --group=pg

test-all:
	./bin/php84 vendor/bin/pest --exclude-group=docker-rig

# Needs a coverage driver (pcov) and the PostgreSQL test database (PGSQL_* variables).
coverage:
	./bin/php84 composer test:coverage
	./bin/php84 composer coverage:check

# Mirrors the CI "Quality" and "Static analysis and contract gates" jobs.
quality:
	composer validate --no-check-publish
	composer validate --no-check-publish --working-dir=packages/core
	composer validate --no-check-publish --working-dir=packages/filament
	composer validate --no-check-publish --working-dir=packages/proxyma-bridge
	composer validate --no-check-publish --working-dir=packages/tariffler-bridge
	composer audit --locked --abandoned=report
	$(MAKE) lint-check
	$(MAKE) analyse
	$(MAKE) refactor-check
	$(MAKE) contracts
