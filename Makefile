.PHONY: lint lint-check analyse gate php-api error-codes config-schema test test-pg quality

lint:
	./bin/php84 vendor/bin/pint

lint-check:
	./bin/php84 vendor/bin/pint --test

analyse:
	./bin/php84 env DB_CONNECTION=pgsql vendor/bin/phpstan analyse --memory-limit=1G --no-progress

gate:
	./bin/php84 vendor/bin/packman gate

php-api:
	./bin/php84 vendor/bin/packman php-api --check

error-codes:
	./bin/php84 vendor/bin/packman error-codes --check

config-schema:
	./bin/php84 vendor/bin/packman config-schema --check

test:
	./bin/php84 vendor/bin/pest --exclude-group=pg --exclude-group=docker-rig

test-pg:
	./bin/php84 vendor/bin/pest --group=pg

quality:
	composer validate --no-check-publish
	composer validate --no-check-publish --working-dir=packages/core
	composer validate --no-check-publish --working-dir=packages/filament
	composer validate --no-check-publish --working-dir=packages/proxyma-bridge
	$(MAKE) lint-check
	$(MAKE) analyse
	$(MAKE) gate
