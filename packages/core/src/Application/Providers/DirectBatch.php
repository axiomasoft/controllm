<?php

declare(strict_types=1);

namespace ControLlm\Application\Providers;

use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Configuration\WireOptions;
use ControLlm\Domain\Enums\AuthHeaderScheme;
use ControLlm\Domain\Enums\OperationPurpose;
use InvalidArgumentException;
use Packman\Attributes\Api;
use SensitiveParameter;
use stdClass;

/**
 * Batch protocol for sealed generation requests. No credentials, transport or authority to charge.
 * Job creation alone never settles an item. Callers must retain the binding until terminal evidence.
 */
#[Api(since: '1.3')]
final readonly class DirectBatch
{
    /** @var array<string,ProviderWireRequest> */
    private array $items;

    private ProviderWireRequest $first;

    private bool $openAi;

    private string $apiVersion;

    private string $path;

    public string $hash;

    /** @param array<array-key,ProviderWireRequest> $requests */
    public function __construct(#[SensitiveParameter] array $requests, private WireOptions $options = new WireOptions)
    {
        if (! array_is_list($requests) || count($requests) < 1 || count($requests) > 1000) {
            throw new InvalidArgumentException('Invalid batch size.');
        }
        $this->first = $first = $requests[0];
        $ctx = $first->operation->context;
        $this->openAi = $ctx->provider === 'openai';
        if (! in_array($ctx->provider, ['openai', 'gemini'], true) || $ctx->billingMode === 'subscription_quota'
            || preg_match('/^[a-zA-Z0-9._-]+$/D', $ctx->model) !== 1
            || $first->authScheme !== ($this->openAi ? AuthHeaderScheme::Bearer : AuthHeaderScheme::XGoogApiKey)) {
            throw new InvalidArgumentException('Invalid direct batch context.');
        }
        if ($this->openAi) {
            $this->apiVersion = 'v1';
        } else {
            if (! in_array($ctx->apiVersion, ['v1', 'v1beta'], true)) {
                throw new InvalidArgumentException('Invalid Gemini batch apiVersion.');
            }
            if (GeminiGenerateContentClient::isGemini4($ctx->model) && $ctx->apiVersion !== 'v1') {
                throw new InvalidArgumentException('Gemini 4 batch requires GA v1 endpoint.');
            }
            $this->apiVersion = $ctx->apiVersion;
        }
        $this->path = $this->openAi ? '/v1/responses' : '/'.$this->apiVersion.'/models/'.$ctx->model.':generateContent';
        $items = [];
        $bytes = 0;
        foreach ($requests as $request) {
            $id = $request->operation->identity->logicalKey;
            $bytes += strlen($request->body);
            if ($bytes > ($this->openAi ? 48_000_000 : 7_500_000) || isset($items[$id])
                || $request->operation->identity->purpose !== OperationPurpose::Generate
                || $request->operation->context->json !== $ctx->json || $request->allowedOrigin !== $first->allowedOrigin
                || $request->endpoint !== $first->allowedOrigin.$this->path || $request->method !== 'POST'
                || $request->headers !== $first->headers || $request->authScheme !== $first->authScheme
                || $request->contentType !== 'application/json' || $request->operation->generation?->cache !== null) {
                throw new InvalidArgumentException('Duplicate, oversized or incompatible batch request.');
            }
            $body = CanonicalJson::decodeObject($request->body);
            if (($body->stream ?? false) !== false || ($body->background ?? false) !== false
                || ($this->openAi ? ($body->model ?? null) !== $ctx->model || ! isset($body->input) : ! isset($body->contents))) {
                throw new InvalidArgumentException('Unsupported batch payload.');
            }
            $items[$id] = $request;
        }
        ksort($items, SORT_STRING);
        $this->items = $items;
        $this->hash = CanonicalJson::hash(array_map(static fn (ProviderWireRequest $wire): string => $wire->fingerprint, $items));
    }

    /** Separate immutable bindings for file upload, job creation, polling and output retrieval. */
    public function inputHash(OperationPurpose $purpose, ?string $remoteId = null): string
    {
        return CanonicalJson::hash(['batch' => $this->hash, 'purpose' => $purpose->value, 'remote' => $remoteId]);
    }

    public function upload(ProviderOperationPlan $plan): ProviderWireRequest
    {
        if (! $this->openAi) {
            throw new InvalidArgumentException('Gemini batches use inline requests.');
        }
        $boundary = $this->options->boundaryPrefix.$this->hash;
        $body = "--{$boundary}\r\nContent-Disposition: form-data; name=\"purpose\"\r\n\r\nbatch\r\n".
            "--{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"input.jsonl\"\r\nContent-Type: application/jsonl\r\n\r\n";
        foreach ($this->items as $key => $request) {
            $body .= json_encode(['custom_id' => $key, 'method' => 'POST', 'url' => $this->path,
                'body' => CanonicalJson::decodeObject($request->body)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
        }

        return $this->wire($plan, OperationPurpose::FileUpload, null, '/v1/files', $body."\r\n--{$boundary}--\r\n", 'multipart/form-data; boundary='.$boundary);
    }

    public function submit(ProviderOperationPlan $plan, ?string $inputFileId = null): ProviderWireRequest
    {
        if ($this->openAi) {
            self::requireId($inputFileId, 'file');
            $endpoint = '/v1/batches';
            $body = ['input_file_id' => $inputFileId, 'endpoint' => $this->path, 'completion_window' => '24h', 'metadata' => ['manifest' => $this->hash]];
        } else {
            if ($inputFileId !== null) {
                throw new InvalidArgumentException('Unexpected file in Gemini inline batch.');
            }
            $endpoint = '/'.$this->apiVersion.'/models/'.$plan->context->model.':batchGenerateContent';
            $rows = [];
            foreach ($this->items as $key => $request) {
                $rows[] = ['request' => CanonicalJson::decodeObject($request->body), 'metadata' => ['key' => $key]];
            }
            $body = ['batch' => ['display_name' => $this->hash, 'input_config' => ['requests' => ['requests' => $rows]]]];
        }

        return $this->wire($plan, OperationPurpose::Generate, $inputFileId, $endpoint, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    public function poll(ProviderOperationPlan $plan, string $jobId): ProviderWireRequest
    {
        self::requireId($jobId, $this->openAi ? 'batch' : 'batches/');

        return $this->wire($plan, OperationPurpose::Lookup, $jobId, ($this->openAi ? '/v1/batches/' : '/'.$this->apiVersion.'/').$jobId, '');
    }

    public function download(ProviderOperationPlan $plan, string $fileId): ProviderWireRequest
    {
        if (! $this->openAi) {
            throw new InvalidArgumentException('Gemini responses are inline.');
        }
        self::requireId($fileId, 'file');

        return $this->wire($plan, OperationPurpose::Lookup, $fileId, '/v1/files/'.$fileId.'/content', '');
    }

    private function wire(ProviderOperationPlan $plan, OperationPurpose $purpose, ?string $id, string $path, #[SensitiveParameter] string $body, string $type = 'application/json'): ProviderWireRequest
    {
        if ($plan->context->json !== $this->first->operation->context->json || $plan->identity->purpose !== $purpose
            || $plan->identity->inputHash !== $this->inputHash($purpose, $id)) {
            throw new InvalidArgumentException('Batch plan drift.');
        }

        return new ProviderWireRequest($plan, $purpose === OperationPurpose::Lookup ? 'GET' : 'POST',
            $this->first->allowedOrigin.$path, $this->first->allowedOrigin, $body, $type, $this->first->headers,
            authScheme: $this->first->authScheme, wireOptions: $this->options);
    }

    /**
     * A pending job has no item receipts. Missing terminal rows remain unresolved, never retried here.
     *
     * @param  array<string,string>  $files  OpenAI output and error files keyed by returned file id.
     * @return array{state:string,terminal:bool,files:list<string>,items:array<string,string>,missing:list<string>}
     */
    public function inspect(string $jobId, #[SensitiveParameter] string $json, #[SensitiveParameter] array $files = []): array
    {
        if (count($files) > 2 || strlen($json) + array_sum(array_map(strlen(...), $files)) > 52_428_800) {
            throw new InvalidArgumentException('Batch result exceeds the bounded read.');
        }
        $job = CanonicalJson::decodeObject($json);
        self::requireId($jobId, $this->openAi ? 'batch' : 'batches/');
        if (($this->openAi ? ($job->id ?? null) : ($job->name ?? null)) !== $jobId) {
            throw new InvalidArgumentException('Unexpected remote job.');
        }
        $metadata = ($job->metadata ?? null) instanceof stdClass ? $job->metadata : null;
        $state = $this->openAi ? ($job->status ?? null) : ($metadata->state ?? null);
        $terminal = $this->openAi
            ? ['completed', 'failed', 'expired', 'cancelled']
            : ['JOB_STATE_SUCCEEDED', 'JOB_STATE_FAILED', 'JOB_STATE_CANCELLED', 'JOB_STATE_EXPIRED'];
        $pending = $this->openAi
            ? ['validating', 'in_progress', 'finalizing', 'cancelling']
            : ['JOB_STATE_PENDING', 'JOB_STATE_RUNNING', 'JOB_STATE_QUEUED'];
        if (! is_string($state) || ! in_array($state, [...$terminal, ...$pending], true)) {
            throw new InvalidArgumentException('Unrecognized batch state.');
        }
        $done = in_array($state, $terminal, true);
        $expected = [];
        $items = [];
        if ($done && $this->openAi) {
            if (($metadata->manifest ?? null) !== $this->hash) {
                throw new InvalidArgumentException('Unexpected batch manifest.');
            }
            foreach ([$job->output_file_id ?? null, $job->error_file_id ?? null] as $file) {
                if ($file === null) {
                    continue;
                }
                $file = self::requireId($file, 'file');
                $expected[] = $file;
                if (isset($files[$file])) {
                    $trimmedContent = rtrim($files[$file], "\r\n");
                    if ($trimmedContent !== '') {
                        foreach (explode("\n", $trimmedContent) as $line) {
                            if (trim($line) === '') {
                                continue;
                            }
                            $item = CanonicalJson::decodeObject($line);
                            $this->accept($items, $item->custom_id ?? null, $item);
                        }
                    }
                }
            }
        } elseif ($done) {
            if (($job->done ?? false) !== true) {
                throw new InvalidArgumentException('Missing Gemini completion proof.');
            }
            $response = ($job->response ?? null) instanceof stdClass ? $job->response : null;
            $rows = $response->inlinedResponses ?? [];
            if ($rows instanceof stdClass) {
                $rows = $rows->inlinedResponses ?? null;
            }
            if (! is_array($rows) || ! array_is_list($rows)) {
                throw new InvalidArgumentException('Invalid inline batch result.');
            }
            $keys = array_keys($this->items);
            foreach ($rows as $i => $item) {
                // Gemini may omit metadata. Positional mapping is safe only for a complete ordered list.
                $meta = $item instanceof stdClass ? ($item->metadata ?? null) : null;
                if ($meta !== null && ! $meta instanceof stdClass) {
                    throw new InvalidArgumentException('Invalid item metadata.');
                }
                $key = $meta->key ?? (count($keys) === count($rows) && ($metadata->displayName ?? null) === $this->hash ? ($keys[$i] ?? null) : null);
                if (($keys[$i] ?? null) !== $key && count($keys) === count($rows)) {
                    throw new InvalidArgumentException('Gemini response order drift.');
                }
                $this->accept($items, $key, $item);
            }
        }
        if (array_diff(array_keys($files), $expected) !== []) {
            throw new InvalidArgumentException('Unbound batch output file.');
        }

        return ['state' => $state, 'terminal' => $done, 'files' => $expected, 'items' => $items, 'missing' => array_values(array_diff(array_keys($this->items), array_keys($items)))];
    }

    /** @param array<string,string> $items */
    private function accept(array &$items, mixed $key, mixed $item): void
    {
        if (! is_string($key) || ! isset($this->items[$key]) || isset($items[$key]) || ! $item instanceof stdClass
            || isset($item->response) === isset($item->error) || ! (($item->response ?? $item->error) instanceof stdClass)) {
            throw new InvalidArgumentException('Invalid, duplicate or unbound batch result.');
        }
        $items[$key] = json_encode($item, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private static function requireId(mixed $id, string $prefix): string
    {
        if (! is_string($id) || preg_match('~^'.preg_quote($prefix, '~').'[A-Za-z0-9_-]{1,160}$~D', $id) !== 1) {
            throw new InvalidArgumentException('Invalid remote identifier.');
        }

        return $id;
    }

    /** @return array{hash:string} */
    public function __debugInfo(): array
    {
        return ['hash' => $this->hash];
    }
}
