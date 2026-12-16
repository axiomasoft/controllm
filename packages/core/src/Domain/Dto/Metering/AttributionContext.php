<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Metering;

use InvalidArgumentException;
use Packman\Attributes\Api;

/**
 * Bounded attribution metadata attached to rate cards and normalized usage records.
 */
#[Api(since: '1.3')]
final readonly class AttributionContext
{
    /** @var array<string, string> */
    public array $dimensions;

    /** @param array<array-key, mixed> $dimensions */
    public function __construct(
        public string $tenantId = '',
        public string $actorRef = '',
        public string $capability = '',
        array $dimensions = [],
    ) {
        if (in_array('', [$tenantId, $actorRef, $capability], true) && [$tenantId, $actorRef, $capability] !== ['', '', '']) {
            throw new InvalidArgumentException('Tenant, actor and capability must be supplied together.');
        }
        $this->dimensions = self::validateDimensions($dimensions);
    }

    /**
     * @param  array<array-key, mixed>  $dimensions
     * @return array<string, string>
     */
    private static function validateDimensions(array $dimensions): array
    {
        if (count($dimensions) > 32) {
            throw new InvalidArgumentException('Attribution supports up to 32 dimensions.');
        }

        $validated = [];
        foreach ($dimensions as $key => $value) {
            $stringKey = (string) $key;
            if (preg_match('/^[a-z0-9_]{1,48}$/D', $stringKey) !== 1
                || ! is_string($value)
                || strlen($value) > 256
                || preg_match('/^[^\x{0000}-\x{001f}\x{007f}-\x{009f}]*$/uD', $value) !== 1) {
                throw new InvalidArgumentException('Invalid attribution dimension.');
            }
            $validated[$stringKey] = $value;
        }

        return $validated;
    }
}
