<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Metering;

use ControLlm\Domain\Enums\BillingMode;
use InvalidArgumentException;
use Packman\Attributes\Api;

/**
 * Canonical provider/model metering specification.
 */
#[Api(since: '1.3')]
final readonly class ModelSpec
{
    public ModelCapabilities $capabilities;

    public function __construct(
        public string $provider,
        public string $model,
        ?ModelCapabilities $capabilities = null,
        public bool $deprecated = false,
        public ?string $apiVersion = null,
        public BillingMode $billingMode = BillingMode::MeteredApi,
    ) {
        if (! self::validIdentifier($provider, 64) || ! self::validIdentifier($model, 128)) {
            throw new InvalidArgumentException('ModelSpec provider and model must be non-empty.');
        }
        $this->capabilities = $capabilities ?? new ModelCapabilities(0, 0);
    }

    public static function validIdentifier(string $value, int $maxLength): bool
    {
        return preg_match('/^.{1,'.$maxLength.'}$/usD', $value) === 1;
    }

    public function key(): string
    {
        return $this->provider.':'.$this->model;
    }
}
