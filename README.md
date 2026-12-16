# ControLlm Monorepo

Governed LLM catalog, deterministic target routing, immutable request/budget ledger, and Filament 5 administration for Laravel 13 on PostgreSQL.

## Packages

- `axiomasoft/controllm-core` (`packages/core`, `ControLlm\`) — standalone core without Proxyma or Filament dependencies.
- `axiomasoft/controllm-filament` (`packages/filament`, `ControLlm\Filament\`) — Filament 5 admin integration.
- `axiomasoft/controllm-proxyma-bridge` (`packages/proxyma-bridge`, `ControLlm\ProxymaBridge\`) — Proxyma egress transport & lock bridge.

## Development

The monorepo resolves Packman and Proxyma from sibling checkouts (`../packman`, `../proxyma`), so clone all three side by side before `composer install`. PHP 8.4 is the qualification runtime (`./bin/php84`); the locked set must also run on 8.5 and 8.6.

| Command | What it checks |
|---|---|
| `make quality` | Composer manifests and advisories, Pint, PHPStan (max), Rector dry run, Packman gates and API/error-code/config-schema manifests |
| `make test` | Unit suite on SQLite |
| `make test-pg` | PostgreSQL suite (`PGSQL_HOST`, `PGSQL_PORT`, `PGSQL_DATABASE`, `PGSQL_USERNAME`, `PGSQL_PASSWORD`) |
| `make coverage` | Full suite with pcov, then the line-coverage floors in `tests/coverage-floors.json` |

## Continuous integration

`.github/workflows/ci.yml` runs on pull requests, pushes to `main` and manual dispatch:

1. **Quality**: actionlint, zizmor, Composer validate/audit, Pint. Everything else waits for it.
2. In parallel: **Static analysis and contract gates** (PHPStan, Rector, Packman), **Tests and coverage** (PHP 8.4 + PostgreSQL 17, coverage floors), **Compatibility** (PHP 8.5/8.6 + PostgreSQL 18).
3. **CI gate**: the single required check; it fails unless every job succeeded.

Packman and Proxyma are checked out at the commits pinned by `PACKMAN_REF` and `PROXYMA_REF` in the workflow; bump them deliberately together with `composer.lock`. Coverage floors only ratchet up: raise them when tests are added, never lower them to make CI pass.
