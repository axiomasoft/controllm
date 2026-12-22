<?php

declare(strict_types=1);

namespace ControLlm\Filament\Internal;

/** @internal Resolve display text at render time, keeping wire identifiers unchanged. */
final class OptionLabels
{
    /**
     * @param  array<string, string>  $options
     * @return array<string, string>
     */
    public static function translate(array $options): array
    {
        foreach ($options as $key => $fallback) {
            $options[$key] = self::label($key, $fallback);
        }

        return $options;
    }

    public static function label(string $value, ?string $fallback = null): string
    {
        $labels = __('controllm::controllm.options');
        $label = is_array($labels) ? ($labels[$value] ?? null) : null;

        return is_string($label) ? $label : ($fallback ?? $value);
    }
}
