# ControLlm Agent Guidelines

- Use `./bin/php84` for PHP 8.4 CLI commands.
- Maintain PHPStan `level: max`, all Packman gates (`make quality`), and Zero-Peer isolation for `packages/core` (never import `Proxyma\*`, `Filament\*`, or `App\*`).
- Never relax `phpstan.neon` or `packman.json` gates.
