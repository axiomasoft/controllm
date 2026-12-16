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

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            self::assertPublicIp($host);

            return;
        }

        if (self::isNonCanonicalIpLiteral($host)) {
            // inet_aton() forms such as "2130706433", "127.1" or "0x7f.0.0.1", as well as
            // malformed IPv6/zone-ID literals, are not IPs to filter_var() but libcurl may still
            // resolve them, bypassing the restricted-range check.
            throw new InvalidArgumentException("Provider endpoint host '{$host}' uses a non-canonical IP literal.");
        }
    }

    private function isAllowListedHost(string $host): bool
    {
        return array_any(
            $this->wireOptions->allowedPrivateHosts,
            static fn (string $allowed): bool => rtrim(strtolower(trim($allowed, "[] \t\n\r\0\x0B")), '.') === $host,
        );
    }

    private static function isNonCanonicalIpLiteral(string $host): bool
    {
        if (str_contains($host, ':') || str_contains($host, '%')) {
            return true;
        }

        return preg_match('/^(?:0x[0-9a-f]*|\d+)(?:\.(?:0x[0-9a-f]*|\d+)){0,3}$/iD', $host) === 1;
    }

    private static function assertPublicIp(string $ip): void
    {
        $packed = inet_pton($ip);
        if ($packed === false) {
            throw new InvalidArgumentException("Provider endpoint IP '{$ip}' is invalid.");
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            throw new InvalidArgumentException("Provider endpoint IP '{$ip}' is in a restricted range.");
        }

        $restrictedCidrs = strlen($packed) === 4
            ? [
                ['0.0.0.0', 8],
                ['10.0.0.0', 8],
                ['100.64.0.0', 10],
                ['127.0.0.0', 8],
                ['169.254.0.0', 16],
                ['172.16.0.0', 12],
                ['192.0.0.0', 24],
                ['192.0.2.0', 24],
                ['192.88.99.0', 24],
                ['192.168.0.0', 16],
                ['198.18.0.0', 15],
                ['198.51.100.0', 24],
                ['203.0.113.0', 24],
                ['224.0.0.0', 4],
                ['240.0.0.0', 4],
            ]
            : [
                ['::', 96],
                ['::ffff:0:0', 96],
                ['::ffff:0:0:0', 96],
                ['64:ff9b::', 96],
                ['64:ff9b:1::', 48],
                ['100::', 64],
                ['2001::', 32],
                ['2001:2::', 48],
                ['2001:db8::', 32],
                ['2002::', 16],
                ['fc00::', 7],
                ['fe80::', 10],
                ['fec0::', 10],
                ['ff00::', 8],
            ];

        foreach ($restrictedCidrs as [$network, $prefixBits]) {
            if (self::matchesCidr($packed, $network, $prefixBits)) {
                throw new InvalidArgumentException("Provider endpoint IP '{$ip}' is in a restricted range.");
            }
        }
    }

    private static function matchesCidr(string $packed, string $network, int $prefixBits): bool
    {
        $netPacked = inet_pton($network);
        if ($netPacked === false || strlen($packed) !== strlen($netPacked)) {
            return false;
        }

        $fullBytes = intdiv($prefixBits, 8);
        $remBits = $prefixBits % 8;

        if ($fullBytes > 0 && substr($packed, 0, $fullBytes) !== substr($netPacked, 0, $fullBytes)) {
            return false;
        }

        if ($remBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remBits)) & 0xFF;

        return (ord($packed[$fullBytes]) & $mask) === (ord($netPacked[$fullBytes]) & $mask);
    }
}
