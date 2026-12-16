<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Transport;

use ControLlm\Configuration\WireOptions;
use ControLlm\Contracts\Billing\OpenAiCostsTransport;
use Illuminate\Http\Client\Factory as HttpFactory;
use InvalidArgumentException;
use Override;
use Packman\Attributes\Api;
use SensitiveParameter;

/**
 * Direct HTTP implementation of OpenAiCostsTransport SPI enforcing SSRF policy and pinned origin matching.
 */
#[Api(since: '1.0')]
final readonly class DirectOpenAiCostsTransport implements OpenAiCostsTransport
{
    public function __construct(
        private WireOptions $wireOptions = new WireOptions,
        private ProviderEndpointPolicy $endpointPolicy = new ProviderEndpointPolicy,
        private ?HttpFactory $http = null,
    ) {}

    #[Override]
    public function get(string $origin, string $url, #[SensitiveParameter] string $adminKey, int $timeoutSeconds): array
    {
        $this->endpointPolicy->assertAllowed($origin);
        $this->endpointPolicy->assertAllowed($url);

        $normalizedOrigin = rtrim($origin, '/');
        if (! str_starts_with($url, $normalizedOrigin.'/')) {
            throw new InvalidArgumentException('OpenAI Costs URL does not match pinned origin.');
        }

        $factory = $this->http ?? new HttpFactory;
        $response = $factory->createPendingRequest()
            ->withoutRedirecting()
            ->withToken($adminKey)
            ->acceptJson()
            // The origin pin and endpoint policy vet only the first URL; never follow a redirect
            // with the organization admin key.
            ->withoutRedirecting()
            ->connectTimeout($this->wireOptions->connectTimeoutSeconds)
            ->timeout(max(1, $timeoutSeconds))
            ->get($url);

        return [
            'status' => $response->status(),
            'body' => $response->body(),
        ];
    }
}
