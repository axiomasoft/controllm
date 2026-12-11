<?php

declare(strict_types=1);

namespace ControLlm\Application\Billing;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Carbon\Exceptions\InvalidFormatException;
use ControLlm\Configuration\BillingOptions;
use ControLlm\Errors\BillingExportUnreadable;
use Packman\Attributes\Api;

/**
 * Reads and strictly validates normalized provider billing CSV exports.
 */
#[Api(since: '1.0')]
final readonly class BillingExportCsvReader
{
    /** @var array<string, list<string>> */
    private const array COLUMN_ALIASES = [
        'date' => ['date', 'day'],
        'cost' => ['cost', 'amount'],
        'currency' => ['currency'],
        'service' => ['service'],
        'sku' => ['sku'],
    ];

    public function __construct(
        private BillingOptions $billingOptions = new BillingOptions,
        private string $timezone = 'UTC',
    ) {}

    /**
     * @return array<string, int> costMicros per day (`Y-m-d`) within `[from, to)`
     */
    public function readByDay(string $exportPath, CarbonInterface $from, CarbonInterface $to): array
    {
        if (! is_readable($exportPath)) {
            throw new BillingExportUnreadable("Billing export file not found or unreadable: {$exportPath}.");
        }

        $handle = fopen($exportPath, 'rb');

        if ($handle === false) {
            throw new BillingExportUnreadable("Billing export file not found or unreadable: {$exportPath}.");
        }

        try {
            $bom = fread($handle, 3);
            if ($bom !== "\xEF\xBB\xBF") {
                rewind($handle);
            }

            $header = fgetcsv($handle, escape: '\\');

            if ($header === false || $header === [null]) {
                throw new BillingExportUnreadable("Billing export is empty (missing header row): {$exportPath}.");
            }

            $headerCells = $this->stringCells($header);
            $columns = $this->resolveColumns($headerCells);
            $columnCount = count($headerCells);
            $byDay = [];
            $rowNumber = 1;

            while (($record = fgetcsv($handle, escape: '\\')) !== false) {
                $rowNumber++;
                if ($record === [null]) {
                    continue;
                }

                $record = $this->stringCells($record);
                if (count($record) > $columnCount) {
                    throw new BillingExportUnreadable(
                        "Row {$rowNumber} contains extra columns (".count($record)." instead of {$columnCount}).",
                    );
                }
                if (! array_key_exists($columns['date'], $record) || ! array_key_exists($columns['cost'], $record)) {
                    throw new BillingExportUnreadable("Row {$rowNumber} is missing required date/cost cells.");
                }

                $this->guardCurrency($record, $columns);

                $rawDate = trim($record[$columns['date']]);
                $day = self::parseStrictDay($rawDate, "row {$rowNumber}", $this->timezone);

                if ($day->lt($from) || $day->gte($to)) {
                    continue;
                }

                $rawCost = self::normalizeCostValue($record[$columns['cost']]);
                if (preg_match('/^(?:0|[1-9]\d{0,11})(?:\.\d{1,18})?$/D', $rawCost) !== 1 || ! is_numeric($rawCost)) {
                    throw new BillingExportUnreadable("Invalid cost '{$rawCost}' for {$rawDate} (row {$rowNumber}).");
                }
                $scaled = bcmul($rawCost, '1000000', 12);
                $rounded = bcadd($scaled, '0.5', 0);
                if (bccomp($rounded, (string) PHP_INT_MAX, 0) > 0 || bccomp($rounded, '0', 0) < 0) {
                    throw new BillingExportUnreadable("Cost overflow '{$rawCost}' for {$rawDate} (row {$rowNumber}).");
                }
                $costMicros = (int) $rounded;
                $key = $day->toDateString();
                $byDay[$key] = self::checkedAdd($byDay[$key] ?? 0, $costMicros, "daily export sum for {$key}");
            }

            return $byDay;
        } finally {
            fclose($handle);
        }
    }

    public static function parseStrictDay(string $rawDate, string $context, string $timezone = 'UTC'): CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $rawDate) !== 1) {
            throw new BillingExportUnreadable("Unable to parse date '{$rawDate}' ({$context}); expected YYYY-MM-DD.");
        }

        $tz = $timezone !== '' ? $timezone : 'UTC';

        try {
            $parsedDay = CarbonImmutable::createFromFormat('!Y-m-d', $rawDate, $tz);
        } catch (InvalidFormatException) {
            throw new BillingExportUnreadable("Unable to parse date '{$rawDate}' ({$context}); expected valid YYYY-MM-DD.");
        }

        $errors = CarbonImmutable::getLastErrors();
        if (! $parsedDay instanceof CarbonImmutable
            || ($errors !== false && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0))
            || $parsedDay->format('Y-m-d') !== $rawDate) {
            throw new BillingExportUnreadable("Non-existent calendar date '{$rawDate}' ({$context}).");
        }

        return $parsedDay->startOfDay();
    }

    public static function checkedAdd(int $left, int $right, string $context): int
    {
        if ($right < 0 || $left > PHP_INT_MAX - $right) {
            throw new BillingExportUnreadable("Integer overflow while summing {$context}.");
        }

        return $left + $right;
    }

    /**
     * @param  list<string>  $record
     * @param  array<string, int>  $columns
     */
    private function guardCurrency(array $record, array $columns): void
    {
        if (! isset($columns['currency'])) {
            return;
        }

        $currency = trim($record[$columns['currency']] ?? '');
        $expectedCurrency = strtoupper($this->billingOptions->currency);

        if ($currency === '' || strtoupper($currency) === $expectedCurrency) {
            return;
        }

        throw new BillingExportUnreadable(
            "Billing export currency '{$currency}' does not match configured currency '{$expectedCurrency}'.",
        );
    }

    /**
     * @param  list<string>  $header
     * @return array<string, int>
     */
    private function resolveColumns(array $header): array
    {
        $columns = [];
        $seenHeaders = [];
        $duplicates = [];
        $unknown = [];

        foreach ($header as $index => $cell) {
            $role = $this->roleFor(strtolower(trim($cell)));

            if ($role === null) {
                $unknown[] = $cell;

                continue;
            }

            if (isset($columns[$role])) {
                $duplicates[] = sprintf('%s (%s, %s)', $role, $seenHeaders[$role], $cell);

                continue;
            }

            $columns[$role] = $index;
            $seenHeaders[$role] = $cell;
        }

        if ($unknown !== []) {
            throw new BillingExportUnreadable(sprintf(
                'Unknown columns in billing export header: %s. Expected: %s.',
                implode(', ', $unknown),
                implode(', ', array_keys(self::COLUMN_ALIASES)),
            ));
        }

        if ($duplicates !== []) {
            throw new BillingExportUnreadable(sprintf(
                'Duplicate or conflicting columns in billing export header: %s.',
                implode('; ', $duplicates),
            ));
        }

        if (! isset($columns['date'], $columns['cost'])) {
            throw new BillingExportUnreadable(sprintf(
                'Billing export header is missing required date/cost columns. Found: %s.',
                implode(', ', $header),
            ));
        }

        return $columns;
    }

    private function roleFor(string $headerCell): ?string
    {
        foreach (self::COLUMN_ALIASES as $role => $aliases) {
            if (in_array($headerCell, $aliases, true)) {
                return $role;
            }
        }

        return null;
    }

    private static function normalizeCostValue(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '';
        }

        if (str_contains($trimmed, '.')) {
            if (preg_match('/^(?:0|[1-9]\d{0,2}(?:,\d{3})+)(?:\.\d{1,18})?$/D', $trimmed) === 1) {
                return str_replace(',', '', $trimmed);
            }

            return $trimmed;
        }

        if (str_contains($trimmed, ',')) {
            if (preg_match('/^[1-9]\d{0,2}(?:,\d{3}){2,}$/D', $trimmed) === 1) {
                return str_replace(',', '', $trimmed);
            }

            if (preg_match('/^(?:0|[1-9]\d{0,11}),\d{1,18}$/D', $trimmed) === 1
                && preg_match('/^[1-9]\d{0,2},\d{3}$/D', $trimmed) !== 1) {
                return str_replace(',', '.', $trimmed);
            }
        }

        return $trimmed;
    }

    /**
     * @param  list<string|null>  $cells
     * @return list<string>
     */
    private function stringCells(array $cells): array
    {
        return array_map(static fn (?string $cell): string => $cell ?? '', $cells);
    }
}
