<?php

declare(strict_types=1);

namespace ControLLM\Tariffler;

use InvalidArgumentException;
use Tariffler\Quotas\Contracts\MeterDefinition;

final readonly class AiCreditsMeterDefinition implements MeterDefinition
{
    public const string METER_ID = 'ai_credits';
    public const int SCALE = 0;

    public function id(): string
    {
        return self::METER_ID;
    }

    public function version(): string
    {
        return '1.0';
    }

    /**
     * @return array{unit: string, scale: int, aggregation: string, dimension_schema: array<string, mixed>}
     */
    public function describe(): array
    {
        return [
            'unit' => 'credit',
            'scale' => self::SCALE,
            'aggregation' => 'additive',
            'dimension_schema' => [],
        ];
    }

    /**
     * @param array<string, mixed> $fact
     */
    public function validate(array $fact): void
    {
        if (isset($fact['credits_minor']) && !preg_match('/\A(?:0|[1-9][0-9]*)\z/', (string) $fact['credits_minor'])) {
            throw new InvalidArgumentException('credits_minor must be a non-negative integer string.');
        }
    }

    /**
     * @param array<string, mixed> $upperBounds
     * @param array<string, mixed> $params
     */
    public function estimate(array $upperBounds, array $params): string
    {
        return $this->extractCredits($upperBounds, $params);
    }

    /**
     * @param array<string, mixed> $confirmedBreakdown
     * @param array<string, mixed> $params
     */
    public function measure(array $confirmedBreakdown, array $params): string
    {
        return $this->extractCredits($confirmedBreakdown, $params);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $params
     */
    private function extractCredits(array $payload, array $params): string
    {
        $raw = $payload['credits_minor'] ?? $params['credits_minor'] ?? '0';
        $value = (string) $raw;
        if (!preg_match('/\A(?:0|[1-9][0-9]*)\z/', $value)) {
            throw new InvalidArgumentException('credits_minor must be a non-negative integer string.');
        }

        return $value;
    }
}
