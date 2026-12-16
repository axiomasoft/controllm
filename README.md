# ControLlm Monorepo

Governed LLM catalog, deterministic target routing, immutable request/budget ledger, and Filament 5 administration for Laravel 13 on PostgreSQL.

## Packages

- `axiomasoft/controllm-core` (`packages/core`, `ControLlm\`) — standalone core without Proxyma, Tariffler, or Filament dependencies (catalog, routing, request/budget ledgers, Ed25519 signed rate cards, zero-float dual valuation, output clamping, multi-provider usage normalizers, and 152-FZ DPA-gated Yandex AI Studio client).
- `axiomasoft/controllm-filament` (`packages/filament`, `ControLlm\Filament\`) — Filament 5 admin integration.
- `axiomasoft/controllm-proxyma-bridge` (`packages/proxyma-bridge`, `ControLlm\ProxymaBridge\`) — Proxyma egress transport & lock bridge.
- `axiomasoft/controllm-tariffler-bridge` (`packages/tariffler-bridge`, `ControLlm\TarifflerBridge\`) — Tariffler Quotas AI credits meter (`controllm.ai_credits`) & metered usage coordination bridge.

## Development

The monorepo resolves Packman, Proxyma, and Tariffler from sibling checkouts (`../packman`, `../proxyma`, `../tariffler`), so clone all four side by side before `composer install`. PHP 8.5 is the qualification runtime (`>=8.5 <8.7`); the locked set must also run on 8.6.

| Command | What it checks |
|---|---|
| `make quality` | Composer manifests and advisories, Pint, PHPStan (max), Rector dry run, Packman gates and API/error-code/config-schema manifests |
| `make test` | Unit suite on SQLite |
| `make test-pg` | PostgreSQL suite (`PGSQL_HOST`, `PGSQL_PORT`, `PGSQL_DATABASE`, `PGSQL_USERNAME`, `PGSQL_PASSWORD`) |
| `make coverage` | Full suite with pcov, then the line-coverage floors in `tests/coverage-floors.json` |

## Continuous integration

`.github/workflows/ci.yml` runs on pull requests, pushes to `main` and manual dispatch:

1. **Quality**: actionlint, zizmor, Composer validate/audit, Pint. Everything else waits for it.
2. In parallel: **Static analysis and contract gates** (PHPStan, Rector, Packman), **Tests and coverage** (PHP 8.5 + PostgreSQL 17, coverage floors), **Compatibility** (PHP 8.6 + PostgreSQL 18).
3. **CI gate**: the single required check; it fails unless every job succeeded.

Packman, Proxyma, and Tariffler are checked out at the commits pinned by `PACKMAN_REF`, `PROXYMA_REF`, and `TARIFFLER_REF` in the workflow; bump them deliberately together with `composer.lock`. Coverage floors only ratchet up: raise them when tests are added, never lower them to make CI pass.
