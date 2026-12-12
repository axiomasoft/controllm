<?php

declare(strict_types=1);

namespace ControLlm\Application\Execution;

use ControLlm\Domain\Enums\ProviderTransportFailure;
use Packman\Attributes\Api;

/** Bounded provider identifiers only. Never copy a response message or submitted prompt. */
#[Api(since: '1.2')]
final class ProviderFailureFacts
{
    /** @return array{}|array{failure_code:string,timeout_phase?:string,provider_code?:string,provider_type?:string} */
    public static function facts(ProviderTransportOutcome $outcome): array
    {
        if ($outcome->failure !== null) {
            $facts = ['failure_code' => $outcome->failure->value];
            if (in_array($outcome->failure, [ProviderTransportFailure::Timeout, ProviderTransportFailure::Deadline], true)) {
                $facts['timeout_phase'] = match (true) {
                    $outcome->responseHeadReceived, $outcome->metrics?->tlsHandshakeMs > 0,
                    $outcome->metrics?->firstByteMs > 0, ($outcome->stats['appconnect_time'] ?? 0) > 0 => 'response',
                    ($outcome->stats['connect_time'] ?? 0) > 0 => 'tls',
                    isset($outcome->stats['connect_time']) => 'connect',
                    default => 'unknown',
                };
            }

            return $facts;
        }
        if ($outcome->status === null || $outcome->status < 400) {
            return [];
        }

        return self::http($outcome->status, $outcome->body() ?? '');
    }

    /** @return array{failure_code:string,provider_code?:string,provider_type?:string} */
    public static function http(int $status, string $body): array
    {
        $json = strlen($body) <= 65536 ? json_decode($body, true, 16) : null;
        $error = is_array($json) && is_array($json['error'] ?? null) ? $json['error'] : [];
        $code = self::machineCode($error['status'] ?? $error['code'] ?? null);
        $type = self::machineCode($error['type'] ?? null);
        $normalized = strtolower(str_replace('-', '_', $code ?? $type ?? ''));
        $facts = ['failure_code' => preg_match('/^[a-z][a-z0-9_.]{0,63}$/D', $normalized) === 1 ? $normalized : 'http_'.$status];
        if ($code !== null) {
            $facts['provider_code'] = $code;
        }
        if ($type !== null) {
            $facts['provider_type'] = $type;
        }

        return $facts;
    }

    private static function machineCode(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        return is_string($value) && preg_match('/^(?!sk-|AIza)[a-zA-Z0-9_.-]{1,64}$/D', $value) === 1 ? $value : null;
    }
}
