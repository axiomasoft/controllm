<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Requests;

use ControLlm\Application\Schema\CanonicalJson;
use InvalidArgumentException;
use Packman\Attributes\Api;
use stdClass;

/** Contains identifiers, never credentials. No route/config lookup on resume. */
#[Api(since: '1.0')]
final readonly class PinnedLlmContext
{
    public string $json;

    /**
     * @param  array<string, bool|int|string|null>  $options
     * @param  array<string, bool|int|string|null>  $thinking
     */
    public function __construct(
        public string $provider,
        public string $account,
        public string $apiVersion,
        public string $model,
        public string $routePolicyVersion,
        public array $options,
        public array $thinking,
        public ?string $catalogAccountId = null,
        public ?string $billingMode = null,
        public ?string $billingTier = null,
    ) {
        foreach ([$provider, $account, $apiVersion, $model, $routePolicyVersion] as $identity) {
            if ($identity === '' || strlen($identity) > 256) {
                throw new InvalidArgumentException('Missing pinned provider identity.');
            }
        }
        if ($catalogAccountId !== null && ($catalogAccountId === '' || strlen($catalogAccountId) > 256)) {
            throw new InvalidArgumentException('Invalid pinned catalog account identity.');
        }
        if ($billingMode !== null && ($billingMode === '' || strlen($billingMode) > 64)) {
            throw new InvalidArgumentException('Invalid pinned billing mode.');
        }
        if ($billingTier !== null && ($billingTier === '' || strlen($billingTier) > 64)) {
            throw new InvalidArgumentException('Invalid pinned billing tier.');
        }
        self::options((object) $options);
        self::options((object) $thinking);
        $encoded = [
            'provider' => $provider,
            'account' => $account,
            'api_version' => $apiVersion,
            'model' => $model,
            'route_policy_version' => $routePolicyVersion,
            'options' => (object) $options,
            'thinking' => (object) $thinking,
        ];
        if ($catalogAccountId !== null) {
            $encoded['catalog_account_id'] = $catalogAccountId;
        }
        if ($billingMode !== null) {
            $encoded['billing_mode'] = $billingMode;
        }
        if ($billingTier !== null) {
            $encoded['billing_tier'] = $billingTier;
        }
        $this->json = CanonicalJson::encode($encoded);
    }

    public static function restore(string $json): self
    {
        $value = json_decode($json, flags: JSON_THROW_ON_ERROR);
        if (! $value instanceof stdClass) {
            throw new InvalidArgumentException('Invalid pinned context.');
        }
        $fields = get_object_vars($value);
        $strings = [];
        foreach (['provider', 'account', 'api_version', 'model', 'route_policy_version'] as $key) {
            if (! is_string($fields[$key] ?? null)) {
                throw new InvalidArgumentException('Invalid pinned context field: '.$key);
            }
            $strings[$key] = $fields[$key];
        }
        $catalogAccountId = self::optionalString($fields, 'catalog_account_id');
        $billingMode = self::optionalString($fields, 'billing_mode');
        $billingTier = self::optionalString($fields, 'billing_tier');
        $context = new self(
            $strings['provider'],
            $strings['account'],
            $strings['api_version'],
            $strings['model'],
            $strings['route_policy_version'],
            self::options($fields['options'] ?? null),
            self::options($fields['thinking'] ?? null),
            $catalogAccountId,
            $billingMode,
            $billingTier,
        );
        if ($context->json !== CanonicalJson::encode($value)) {
            throw new InvalidArgumentException('Unrecognized pinned context fields.');
        }

        return $context;
    }

    /** @param array<mixed> $fields */
    private static function optionalString(array $fields, string $key): ?string
    {
        if (! array_key_exists($key, $fields) || $fields[$key] === null) {
            return null;
        }
        if (! is_string($fields[$key])) {
            throw new InvalidArgumentException('Invalid pinned context field: '.$key);
        }

        return $fields[$key];
    }

    /** @return array<string, bool|int|string|null> */
    private static function options(mixed $value): array
    {
        if (! $value instanceof stdClass) {
            throw new InvalidArgumentException('Options must be a closed snapshot object.');
        }
        $options = [];
        foreach (get_object_vars($value) as $key => $option) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Option names must be strings.');
            }
            if (! is_bool($option) && ! is_int($option) && ! is_string($option) && $option !== null) {
                throw new InvalidArgumentException('Options require exact scalar values.');
            }
            $options[$key] = $option;
        }

        return $options;
    }
}
