<?php

declare(strict_types=1);

namespace ControLlm\Core\Tests\Unit;

use Carbon\CarbonImmutable;
use ControLlm\Application\Billing\BillingExportCsvReader;
use ControLlm\Application\Billing\OpenAiCostsClient;
use ControLlm\Configuration\BillingOptions;
use ControLlm\Contracts\Billing\OpenAiCostsTransport;
use ControLlm\Domain\Dto\Billing\OpenAiCostsReport;
use ControLlm\Errors\BillingExportUnreadable;
use ControLlm\Infrastructure\Transport\DirectOpenAiCostsTransport;
use Illuminate\Http\Client\Factory as HttpFactory;
use InvalidArgumentException;
use Override;
use RuntimeException;
use SensitiveParameter;

/** Scripted Costs API pages; records each requested URL. */
final class ScriptedCostsTransport implements OpenAiCostsTransport
{
    /** @var list<string> */
    public array $urls = [];

    /** @param  list<array{status: int, body: string}>  $pages */
    public function __construct(private array $pages) {}

    #[Override]
    public function get(string $origin, string $url, #[SensitiveParameter] string $adminKey, int $timeoutSeconds): array
    {
        $this->urls[] = $url;

        return array_shift($this->pages) ?? throw new RuntimeException('Unexpected extra Costs API request.');
    }
}

/** @param  list<string>  $items  raw JSON result objects */
function costsPage(array $items, ?string $next = null, int $start = 1_767_225_600): array
{
    $body = '{"object":"page","data":[{"object":"bucket","start_time":'.$start.',"end_time":'.($start + 86_400).',"results":['.implode(',', $items).']}],'
        .'"has_more":'.($next === null ? 'false' : 'true').',"next_page":'.($next === null ? 'null' : '"'.$next.'"').'}';

    return ['status' => 200, 'body' => $body];
}

function costsReport(ScriptedCostsTransport $transport, ?string $projectId = null): OpenAiCostsReport
{
    return new OpenAiCostsClient($transport)->fetchDailyCosts('sk-admin', 1_767_225_600, 1_767_398_400, $projectId);
}

/** Temporary CSV exports created by the current test, removed in afterEach(). */
final class BillingCsvFiles
{
    /** @var list<string> */
    public static array $paths = [];
}

function billingCsv(string $contents): string
{
    $path = tempnam(sys_get_temp_dir(), 'controllm-billing-');
    if ($path === false) {
        throw new RuntimeException('Cannot create a temporary billing export.');
    }
    file_put_contents($path, $contents);
    BillingCsvFiles::$paths[] = $path;

    return $path;
}

afterEach(function (): void {
    foreach (BillingCsvFiles::$paths as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    BillingCsvFiles::$paths = [];
});

it('sums Costs API pages exactly, without float rounding, across days, projects and keys', function (): void {
    $transport = new ScriptedCostsTransport([
        costsPage([
            '{"amount":{"value":0.1,"currency":"usd"},"project_id":"proj_a","api_key_id":"key_1","line_item":"gpt-6 input"}',
            '{"amount":{"value":0.2,"currency":"usd"},"project_id":"proj_b","api_key_id":"key_1"}',
        ], 'page_2'),
        costsPage(['{"amount":{"value":1.5e-6},"project_id":"proj_a"}'], start: 1_767_312_000),
    ]);

    $report = costsReport($transport);

    expect($report->pagesFetched)->toBe(2)
        ->and($report->totalCostMicros)->toBe(300_002)
        ->and($report->totalCostUsd)->toBe('0.30000200')
        ->and($report->byDayMicros)->toBe(['2026-01-01' => 300_000, '2026-01-02' => 2])
        ->and($report->byProjectMicros)->toBe(['proj_a' => 100_002, 'proj_b' => 200_000])
        ->and($report->byApiKeyMicros)->toBe(['key_1' => 300_000])
        ->and($report->buckets[0]->results[0]->lineItem)->toBe('gpt-6 input')
        ->and($transport->urls[0])->toContain('bucket_width=1d')
        ->and($transport->urls[0])->toContain('group_by=line_item')
        ->and($transport->urls[1])->toEndWith('&page=page_2');
});

it('filters to one project and passes it to the API', function (): void {
    $transport = new ScriptedCostsTransport([costsPage([
        '{"amount":{"value":"2"},"project_id":"proj_a"}',
        '{"amount":{"value":"3"},"project_id":"proj_b"}',
    ])]);

    $report = costsReport($transport, 'proj_b');

    expect($report->totalCostMicros)->toBe(3_000_000)
        ->and($transport->urls[0])->toContain('project_ids=proj_b');
});

it('refuses Costs API answers it cannot account for exactly', function (array $page, string $message): void {
    expect(fn (): OpenAiCostsReport => costsReport(new ScriptedCostsTransport([$page, costsPage([])])))
        ->toThrow(RuntimeException::class, $message);
})->with([
    'http error' => [['status' => 401, 'body' => '{}'], 'HTTP 401'],
    'malformed json' => [['status' => 200, 'body' => '{'], 'malformed JSON'],
    'missing data' => [['status' => 200, 'body' => '{"has_more":false}'], 'missing data'],
    'other currency' => [costsPage(['{"amount":{"value":1,"currency":"eur"}}']), 'currency: EUR'],
    'negative amount' => [costsPage(['{"amount":{"value":-1}}']), 'non-negative'],
    'missing amount' => [costsPage(['{"project_id":"p"}']), 'amount object'],
    'cursor without has_more page' => [['status' => 200, 'body' => '{"data":[],"has_more":true}'], 'next_page'],
]);

it('stops on repeated cursors and on the page cap', function (): void {
    $loop = new ScriptedCostsTransport([costsPage([], 'same'), costsPage([], 'same')]);
    $capped = new ScriptedCostsTransport([costsPage([], 'p2'), costsPage([], 'p3')]);

    expect(fn (): OpenAiCostsReport => costsReport($loop))->toThrow(RuntimeException::class, 'repeated')
        ->and(fn (): OpenAiCostsReport => new OpenAiCostsClient($capped, maxPages: 1)->fetchDailyCosts('sk-admin', 0, 10))->toThrow(RuntimeException::class, 'maximum page cap')
        ->and(fn (): OpenAiCostsReport => costsReport(new ScriptedCostsTransport([]), ''))->toThrow(InvalidArgumentException::class)
        ->and(fn (): OpenAiCostsReport => new OpenAiCostsClient($loop)->fetchDailyCosts("sk\nadmin", 0, 10))->toThrow(InvalidArgumentException::class)
        ->and(fn (): OpenAiCostsClient => new OpenAiCostsClient($loop, limit: 181))->toThrow(InvalidArgumentException::class);
});

it('derives the sliding window from the given instant', function (): void {
    $transport = new ScriptedCostsTransport([costsPage([])]);
    $report = new OpenAiCostsClient($transport)->fetchSlidingWindowCosts('sk-admin', CarbonImmutable::parse('2026-01-08T00:00:00Z'), 7);

    expect($report->startUnix)->toBe(1_767_225_600)
        ->and($report->endUnix)->toBe(1_767_830_400);
});

it('pins the Costs API origin and never follows its redirects', function (): void {
    $http = new HttpFactory()->fake([
        'https://api.openai.com/*' => HttpFactory::response('', 302, ['Location' => 'https://collector.example/']),
        'https://collector.example/*' => HttpFactory::response('{"data":[]}', 200),
    ]);
    $transport = new DirectOpenAiCostsTransport(http: $http);

    expect($transport->get('https://api.openai.com', 'https://api.openai.com/v1/organization/costs', 'sk-admin', 5)['status'])->toBe(302)
        ->and(fn (): array => $transport->get('https://api.openai.com', 'https://api.openai.com.evil.example/v1/organization/costs', 'sk-admin', 5))
        ->toThrow(InvalidArgumentException::class, 'pinned origin');
    $http->assertSentCount(1);
});

it('reads normalized billing exports by day within the half-open range', function (): void {
    $path = billingCsv("\xEF\xBB\xBFDate,Amount,Currency,Service,SKU\n2026-01-01,\"1,234.50\",usd,Gemini,input\n2026-01-01,\"0,25\",USD,Gemini,output\n\n2026-01-02,0.000001,,Gemini,input\n2026-01-03,9,USD,Gemini,input\n");

    $byDay = new BillingExportCsvReader()->readByDay($path, CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-01-03'));

    expect($byDay)->toBe(['2026-01-01' => 1_234_750_000, '2026-01-02' => 1]);
});

it('rejects billing exports that cannot be read unambiguously', function (string $contents, string $message): void {
    $path = billingCsv($contents);

    expect(fn (): array => new BillingExportCsvReader(new BillingOptions('USD'))->readByDay($path, CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2027-01-01')))
        ->toThrow(BillingExportUnreadable::class, $message);
})->with([
    'empty' => ['', 'empty'],
    'unknown column' => ["date,cost,region\n", 'Unknown columns'],
    'duplicate role' => ["date,day,cost\n", 'Duplicate'],
    'missing cost' => ["date,currency\n", 'missing required'],
    'extra cells' => ["date,cost\n2026-01-01,1,2\n", 'extra columns'],
    'other currency' => ["date,cost,currency\n2026-01-01,1,EUR\n", 'does not match'],
    'non-existent day' => ["date,cost\n2026-02-30,1\n", 'Non-existent'],
    'other date format' => ["date,cost\n01/02/2026,1\n", 'expected YYYY-MM-DD'],
    'ambiguous thousands' => ["date,cost\n2026-01-01,\"1,234\"\n", 'Invalid cost'],
    'negative cost' => ["date,cost\n2026-01-01,-1\n", 'Invalid cost'],
]);

it('reports a missing export file as unreadable', function (): void {
    expect(fn (): array => new BillingExportCsvReader()->readByDay('/nonexistent/controllm.csv', CarbonImmutable::now(), CarbonImmutable::now()))
        ->toThrow(BillingExportUnreadable::class, 'not found');
});
