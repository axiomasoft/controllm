<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Transport;

use ControLlm\Application\Execution\ProviderTransportOutcome;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Configuration\WireOptions;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\RequestException;
use Packman\Attributes\Api;
use SensitiveParameter;
use Throwable;

/**
 * Direct outbound HTTP transport for host-direct provider calls with SSRF policy and fail-closed unknown failures.
 */
#[Api(since: '1.0')]
final readonly class DirectHttpTransport
{
    public function __construct(
        private WireOptions $wireOptions = new WireOptions,
        private ProviderEndpointPolicy $endpointPolicy = new ProviderEndpointPolicy,
        private ?HttpFactory $http = null,
    ) {}

    public function send(
        ProviderWireRequest $wire,
        #[SensitiveParameter] string $apiKey,
        string $physicalCallId,
    ): ProviderTransportOutcome {
        try {
            $this->endpointPolicy->assertAllowed($wire->endpoint);
            $headers = $wire->preparedHeaders($apiKey, $physicalCallId);

            $factory = $this->http ?? new HttpFactory;
            $pending = $factory->createPendingRequest()
                ->withoutRedirecting()
                ->withHeaders($headers)
                // The endpoint policy vets only the first URL: a followed redirect could reach a
                // private address and would replay provider key headers to an unvetted host.
                ->withoutRedirecting()
                ->connectTimeout($this->wireOptions->connectTimeoutSeconds)
                ->timeout($this->wireOptions->totalTimeoutSeconds);

            if ($wire->body !== '' && ! in_array($wire->method, ['GET', 'DELETE'], true)) {
                $pending = $pending->withBody($wire->body, $wire->contentType);
            }

            $response = $pending->send($wire->method, $wire->endpoint);

            return new ProviderTransportOutcome(
                physicalCallId: $physicalCallId,
                status: $response->status(),
                body: $response->body(),
                failure: null,
                headers: self::normalizeHeaders($response->headers()),
            );
        } catch (RequestException $e) {
            if ($e->response !== null) {
                return new ProviderTransportOutcome(
                    physicalCallId: $physicalCallId,
                    status: $e->response->status(),
                    body: $e->response->body(),
                    failure: null,
                    headers: self::normalizeHeaders($e->response->headers()),
                );
            }

            return ProviderTransportOutcome::unknown($e, $physicalCallId);
        } catch (Throwable $e) {
            return ProviderTransportOutcome::unknown($e, $physicalCallId);
        }
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @return array<string, list<string>>
     */
    private static function normalizeHeaders(array $raw): array
    {
        $normalized = [];
        foreach ($raw as $name => $values) {
            $key = (string) $name;
            if (is_array($values)) {
                $list = [];
                foreach ($values as $v) {
                    if (is_scalar($v)) {
                        $list[] = (string) $v;
                    }
                }
                $normalized[$key] = $list;
            } elseif (is_scalar($values)) {
                $normalized[$key] = [(string) $values];
            }
        }

        return $normalized;
    }
}
