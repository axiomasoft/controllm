<?php

declare(strict_types=1);

namespace ControLlm\Core\Tests\Unit;

use ControLlm\Configuration\WireOptions;
use ControLlm\Infrastructure\Transport\ProviderEndpointPolicy;
use InvalidArgumentException;

it('accepts public HTTPS provider endpoints', function (string $url): void {
    expect(new ProviderEndpointPolicy()->isAllowed($url))->toBeTrue();
})->with([
    'openai' => 'https://api.openai.com/v1/responses',
    'gemini' => 'https://generativelanguage.googleapis.com/v1/models/gemini-4-pro:generateContent',
    'public ipv4' => 'https://8.8.8.8/v1',
    'explicit port' => 'https://api.openai.com:443/v1',
]);

it('rejects endpoints that could reach private or local services', function (string $url): void {
    $policy = new ProviderEndpointPolicy;

    expect($policy->isAllowed($url))->toBeFalse()
        ->and(fn () => $policy->assertAllowed($url))->toThrow(InvalidArgumentException::class);
})->with([
    'empty' => '',
    'whitespace inside' => "https://api.openai.com/v1\n/responses",
    'plain http' => 'http://api.openai.com/v1',
    'no host' => 'https:///v1',
    'credentials' => 'https://user:secret@api.openai.com/v1',
    'fragment' => 'https://api.openai.com/v1#frag',
    'localhost' => 'https://localhost/v1',
    'localhost with trailing dot' => 'https://localhost./v1',
    'localhost subdomain' => 'https://api.localhost/v1',
    'mdns' => 'https://printer.local/v1',
    'internal' => 'https://metadata.google.internal/computeMetadata',
    'loopback' => 'https://127.0.0.1/v1',
    'private' => 'https://10.1.2.3/v1',
    'link local metadata' => 'https://169.254.169.254/latest/meta-data',
    'unspecified' => 'https://0.0.0.0/v1',
    'ipv6 loopback' => 'https://[::1]/v1',
    'ipv4 mapped ipv6' => 'https://[::ffff:127.0.0.1]/v1',
    'ipv6 unique local' => 'https://[fc00::1]/v1',
    'decimal ipv4' => 'https://2130706433/v1',
    'short ipv4' => 'https://127.1/v1',
    'hex ipv4' => 'https://0x7f.0.0.1/v1',
    'octal ipv4' => 'https://0177.0.0.1/v1',
    'unsupported scheme' => 'ftp://api.openai.com/v1',
]);

it('lets operators allow-list private hosts over http or https only', function (): void {
    $policy = new ProviderEndpointPolicy(new WireOptions(allowedPrivateHosts: ['llm-gateway.internal', '[::1]']));

    expect($policy->isAllowed('http://llm-gateway.internal:8080/v1'))->toBeTrue()
        ->and($policy->isAllowed('https://LLM-Gateway.internal/v1'))->toBeTrue()
        ->and($policy->isAllowed('https://[::1]/v1'))->toBeTrue()
        ->and($policy->isAllowed('ftp://llm-gateway.internal/v1'))->toBeFalse()
        ->and($policy->isAllowed('https://other.internal/v1'))->toBeFalse();
});
