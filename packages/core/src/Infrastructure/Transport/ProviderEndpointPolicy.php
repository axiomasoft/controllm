<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Transport;

use ControLlm\Configuration\WireOptions;
use InvalidArgumentException;
use Packman\Attributes\Api;

/**
 * Shared SSRF-prevention policy for outbound provider base URLs and DirectHttpTransport endpoints.
 */
#[Api(since: '1.0')]
final readonly class ProviderEndpointPolicy
{
    public function __construct(
        private WireOptions $wireOptions = new WireOptions,
    ) {}

    public function isAllowed(string $url): bool
    {
        try {
            $this->assertAllowed($url);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    public function assertAllowed(string $url): void
    {
        $trimmed = trim($url);
        if ($trimmed === '' || preg_match('/[\x00-\x20\x7f]/', $trimmed) === 1) {
            throw new InvalidArgumentException('Invalid provider endpoint URL.');
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('Provider endpoint URL must include scheme and host without credentials or fragments.');
        }

        $scheme = strtolower($parts['scheme']);
        // A fully qualified name may end with a dot ("localhost."); compare the name without it.
        $host = rtrim(strtolower(trim($parts['host'], '[]')), '.');
        if ($host === '') {
            throw new InvalidArgumentException('Provider endpoint host must be non-empty.');
        }

        if ($this->isAllowListedHost($host)) {
            if (! in_array($scheme, ['https', 'http'], true)) {
                throw new InvalidArgumentException('Allow-listed provider endpoint requires http or https scheme.');
            }

            return;
        }

        if ($scheme !== 'https') {
            throw new InvalidArgumentException('Provider endpoint must use HTTPS.');
        }

        if ($host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')) {
            throw new InvalidArgumentException("Provider endpoint host '{$host}' is not permitted.");
        }

        if (filter_var($host, FILTER_VALIDATE_IP) === false && self::isLegacyNumericIpv4($host)) {
            // inet_aton() forms such as "2130706433", "127.1" or "0x7f.0.0.1" are not IPs to
            // filter_var() but libcurl still connects to them, so they would bypass the range check.
            throw new InvalidArgumentException("Provider endpoint host '{$host}' is a non-canonical IPv4 literal.");
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new InvalidArgumentException("Provider endpoint IP '{$host}' is in a restricted range.");
            }
        }
    }

    private static function isLegacyNumericIpv4(string $host): bool
    {
        return preg_match('/^(?:0x[0-9a-f]*|\d+)(?:\.(?:0x[0-9a-f]*|\d+)){0,3}$/iD', $host) === 1;
    }

    private function isAllowListedHost(string $host): bool
    {
        return array_any($this->wireOptions->allowedPrivateHosts, fn (string $allowed): bool => strtolower(trim($allowed, "[] \t\n\r\0\x0B")) === $host);
    }
}
