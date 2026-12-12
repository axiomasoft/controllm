<?php

declare(strict_types=1);

namespace ControLlm\Application\Providers;

use ControLlm\Application\Execution\ProviderCodecs;
use ControLlm\Application\Execution\ReceiptPolicies;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Configuration\WireOptions;
use ControLlm\Contracts\Providers\ExternalProviderDriver;
use ControLlm\Contracts\Providers\ProviderDriver;
use Packman\Attributes\Api;
use Psr\Log\LoggerInterface;

/**
 * Registers built-in provider drivers and external ProviderDriver SPI plugins into codecs and policies.
 */
#[Api(since: '1.0')]
final readonly class ProviderDriverRegistry
{
    /** @var array<string, ProviderDriver> */
    private array $driversByKey;

    /**
     * @param  iterable<ProviderDriver>  $drivers
     */
    public function __construct(
        private WireOptions $wireOptions = new WireOptions,
        private ControLlmOptions $options = new ControLlmOptions,
        iterable $drivers = [],
        private ?LoggerInterface $logger = null,
    ) {
        $indexed = [];
        foreach ($drivers as $driver) {
            $indexed[$driver->key()] = $driver;
        }
        $this->driversByKey = $indexed;
    }

    public function registerInto(ProviderCodecs $codecs, ReceiptPolicies $policies): void
    {
        $codecs->register('gemini', new GeminiWireCodec($this->wireOptions));
        $codecs->register('openai', new OpenAiResponsesClient(wireOptions: $this->wireOptions));
        $codecs->register('openai_compatible', new OpenAiChatCompletionsClient(wireOptions: $this->wireOptions));

        $geminiPolicy = new GeminiAssetReceiptPolicy($this->logger);
        $policies->register('gemini', $geminiPolicy);
        $policies->register('gemini_asset', $geminiPolicy);

        $openAiPolicy = new OpenAiReceiptPolicy($this->logger);
        $policies->register('openai', $openAiPolicy);
        $policies->register('openai_compatible', $openAiPolicy);

        foreach ($this->driversByKey as $key => $driver) {
            $codecs->register($key, $driver->wireCodec());
            $policies->register($key, $driver->receiptPolicy());
        }
    }

    public function findDriver(string $key): ?ProviderDriver
    {
        return $this->driversByKey[$key] ?? null;
    }

    public function findExternalDriver(string $key): ?ExternalProviderDriver
    {
        $driver = $this->driversByKey[$key] ?? null;

        return $driver instanceof ExternalProviderDriver ? $driver : null;
    }

    public function isAsyncPolling(string $provider): bool
    {
        return $this->findExternalDriver($provider)?->isAsyncPolling() ?? false;
    }

    public function options(): ControLlmOptions
    {
        return $this->options;
    }

    public function buildCodecs(): ProviderCodecs
    {
        $codecs = new ProviderCodecs;
        $this->registerInto($codecs, new ReceiptPolicies);

        return $codecs;
    }

    public function buildPolicies(): ReceiptPolicies
    {
        $policies = new ReceiptPolicies;
        $this->registerInto(new ProviderCodecs, $policies);

        return $policies;
    }
}
