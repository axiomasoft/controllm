<?php

declare(strict_types=1);

/**
 * Fails when line coverage in a Clover report drops below the floors in tests/coverage-floors.json.
 *
 * Usage: php scripts/coverage-floor.php build/coverage/clover.xml [--summary <markdown file>]
 *
 * Floors are a ratchet: raise them when coverage grows, never lower them to make a change pass.
 */
final readonly class CoverageFloorCheck
{
    /** @param array<string, float> $floors path prefix (relative to the repository root, '' = total) => minimum percent */
    private function __construct(
        private string $root,
        private array $floors,
    ) {}

    public static function fromFile(string $root, string $floorsPath): self
    {
        $raw = file_get_contents($floorsPath);
        if ($raw === false) {
            throw new RuntimeException("Cannot read coverage floors: {$floorsPath}.");
        }

        $decoded = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        if (! is_array($decoded) || ! is_array($decoded['floors'] ?? null)) {
            throw new RuntimeException('coverage-floors.json must contain a "floors" object.');
        }

        $floors = [];
        foreach ($decoded['floors'] as $path => $minimum) {
            if (! is_string($path) || (! is_int($minimum) && ! is_float($minimum)) || $minimum < 0 || $minimum > 100) {
                throw new RuntimeException('Every coverage floor must map a path to a percentage between 0 and 100.');
            }
            $floors[$path === 'total' ? '' : rtrim($path, '/').'/'] = (float) $minimum;
        }

        return new self(rtrim($root, '/').'/', $floors);
    }

    /** @return list<array{path: string, covered: int, statements: int, percent: float, floor: float, ok: bool}> */
    public function evaluate(string $cloverPath): array
    {
        $previous = libxml_use_internal_errors(true);
        $clover = simplexml_load_file($cloverPath);
        libxml_use_internal_errors($previous);
        if ($clover === false) {
            throw new RuntimeException("Cannot parse Clover report: {$cloverPath}.");
        }

        // Covered and total statements per floor prefix.
        $totals = [];
        foreach (array_keys($this->floors) as $prefix) {
            $totals[$prefix] = [0, 0];
        }
        $files = $clover->xpath('//file');
        if (! is_array($files)) {
            throw new RuntimeException("Cannot query files in Clover report: {$cloverPath}.");
        }

        foreach ($files as $file) {
            $name = (string) $file['name'];
            $relative = str_starts_with($name, $this->root) ? substr($name, strlen($this->root)) : $name;
            $metrics = $file->metrics;
            $statements = (int) $metrics['statements'];
            $covered = (int) $metrics['coveredstatements'];
            foreach (array_keys($totals) as $prefix) {
                if ($prefix === '' || str_starts_with($relative, $prefix)) {
                    $totals[$prefix] = [$totals[$prefix][0] + $covered, $totals[$prefix][1] + $statements];
                }
            }
        }

        $rows = [];
        foreach ($totals as $prefix => [$covered, $statements]) {
            if ($statements === 0) {
                throw new RuntimeException("No statements found under '{$prefix}'; is the floor path still right?");
            }
            $percent = floor($covered * 1000 / $statements) / 10;
            $floor = $this->floors[$prefix];
            $rows[] = [
                'path' => $prefix === '' ? 'total' : rtrim($prefix, '/'),
                'covered' => $covered,
                'statements' => $statements,
                'percent' => $percent,
                'floor' => $floor,
                'ok' => $percent >= $floor,
            ];
        }

        return $rows;
    }
}

$rawArgv = $_SERVER['argv'] ?? [];
$arguments = is_array($rawArgv) ? array_values(array_slice($rawArgv, 1)) : [];
$clover = $arguments[0] ?? null;
$summaryIndex = array_search('--summary', $arguments, true);
$summary = is_int($summaryIndex) ? ($arguments[$summaryIndex + 1] ?? null) : null;
if (! is_string($clover) || str_starts_with($clover, '--') || ($summaryIndex !== false && ! is_string($summary))) {
    fwrite(STDERR, "Usage: php scripts/coverage-floor.php <clover.xml> [--summary <file>]\n");
    exit(2);
}

$root = dirname(__DIR__);

try {
    $rows = CoverageFloorCheck::fromFile($root, $root.'/tests/coverage-floors.json')->evaluate($clover);
} catch (RuntimeException|JsonException $exception) {
    fwrite(STDERR, 'coverage-floor: '.$exception->getMessage()."\n");
    exit(2);
}

$lines = ['| Path | Lines | Coverage | Floor | |', '|---|---:|---:|---:|---|'];
$failed = false;
foreach ($rows as $row) {
    $failed = $failed || ! $row['ok'];
    $lines[] = sprintf('| %s | %d/%d | %.1f%% | %.1f%% | %s |', $row['path'], $row['covered'], $row['statements'], $row['percent'], $row['floor'], $row['ok'] ? 'ok' : 'BELOW FLOOR');
}
$table = implode("\n", $lines)."\n";
echo $table;
if (is_string($summary)) {
    file_put_contents($summary, "### Line coverage\n\n".$table, FILE_APPEND);
}

exit($failed ? 1 : 0);
