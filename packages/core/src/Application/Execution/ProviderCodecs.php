<?php

declare(strict_types=1);

namespace ControLlm\Application\Execution;

use ControLlm\Application\Providers\AgentHubWireCodec;
use ControLlm\Application\Providers\GeminiWireCodec;
use ControLlm\Application\Providers\OpenAiChatCompletionsClient;
use ControLlm\Application\Providers\OpenAiResponsesClient;
use ControLlm\Configuration\WireOptions;
use ControLlm\Contracts\Providers\ProviderWireCodec;
use ControLlm\Errors\OperationDenied;
use Illuminate\Container\Attributes\Singleton;
use Packman\Attributes\Api;

/**
 * Registry of provider wire codecs; fails closed when a provider codec is unregistered.
 */
#[Api(since: '1.0')]
#[Singleton]
final class ProviderCodecs
{
    /** @var array<string, ProviderWireCodec> */
    private array $codecs = [];

    public static function default(WireOptions $wireOptions = new WireOptions): self
    {
        $registry = new self;
        $registry->register('gemini', new GeminiWireCodec($wireOptions));
        $registry->register('agenthub', new AgentHubWireCodec);
        $registry->register('openai', new OpenAiResponsesClient);
        $registry->register('openai_compatible', new OpenAiChatCompletionsClient);

        return $registry;
    }

    public function register(string $provider, ProviderWireCodec $codec): void
    {
        $this->codecs[$provider] = $codec;
    }

    public function has(string $provider): bool
    {
        return isset($this->codecs[$provider]);
    }

    public function for(string $provider): ProviderWireCodec
    {
        return $this->codecs[$provider] ?? throw new OperationDenied('provider_codec_unregistered');
    }

    /** @return list<string> */
    public function codes(): array
    {
        return array_keys($this->codecs);
    }
}
