# Quality proposals

Findings from the December 2026 audit that are larger than a focused fix. Each item states the problem, why it was not changed in the audit branch, and a proposed direction.

## 1. Test coverage is far below the declared target

`packman.json` declares `min_coverage: 90`, but nothing enforces it. Measured line coverage (pcov, full suite including PostgreSQL):

| Path | Coverage |
|---|---:|
| total | 44.8% |
| `packages/core/src` | 51.5% |
| `packages/filament/src` | 5.1% |
| `packages/proxyma-bridge/src` | 65.8% |

CI now enforces these values as ratchet floors (`tests/coverage-floors.json`, `scripts/coverage-floor.php`) so coverage cannot regress. Proposal: add Livewire/Filament page tests for the admin resources (the largest gap), cover the repositories in `Infrastructure/Repositories` through the PostgreSQL group, and raise the floors after each step until the declared 90% is reachable; then let the floor file replace the unenforced `min_coverage` value.

## 2. DNS rebinding in provider endpoint validation

`ProviderEndpointPolicy` validates the literal host of a configured endpoint (HTTPS only, no private, loopback or non-canonical numeric IPv4 literals) and the direct transports no longer follow redirects. A hostname that resolves to a private address at connect time is still accepted, because resolution happens later inside Guzzle/cURL. Fixing this needs a resolve-and-pin step (resolve once, reject private ranges, pass the address to cURL via `CURLOPT_RESOLVE`) or routing all provider egress through the Proxyma bridge, which already owns egress policy. This is an architectural choice and was left out of the audit branch.

## 3. Credits and refunds in the OpenAI Costs API

`OpenAiCostsClient` accepts only non-negative `amount.value` and `CostMath::usdStringToMicros` asserts non-negative input, so a single negative line item (credit, refund or adjustment) aborts the whole reconciliation with an exception. Whether credits should net against spend, be recorded separately or be ignored is a billing-policy decision; until it is made, failing loudly is the safe behaviour. Proposal: model credits as a separate signed line-item kind and keep reserved/settled amounts non-negative.

## 4. Mutation testing as an on-demand deep check

With coverage around 45%, mutation testing would mostly report uncovered code. Once the floors pass roughly 70% for `packages/core/src`, add an Infection job triggered only by `workflow_dispatch` (no schedule), scoped to `packages/core/src/Application` and `Domain`, with a minimum covered MSI that ratchets like the coverage floors.

## 5. CI follow-ups for the repository owner

- Mark **CI gate** as the only required status check in branch protection for `main`.
- `PACKMAN_REF` and `PROXYMA_REF` pin the sibling repositories; bump them manually together with `composer.lock` (no update bots by policy).
