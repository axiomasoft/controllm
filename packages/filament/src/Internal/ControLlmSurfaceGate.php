<?php

declare(strict_types=1);

namespace ControLlm\Filament\Internal;

use ControLlm\Filament\ControLlmPlugin;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Packman\Attributes\Internal;

/**
 * Fail-closed authorization helper for ControLlm Filament resources, pages, and widgets.
 *
 * @internal
 */
#[Internal]
final readonly class ControLlmSurfaceGate
{
    public static function allows(string $ability, ?Model $record = null): bool
    {
        $panel = Filament::getCurrentOrDefaultPanel();
        if ($panel === null || ! $panel->hasPlugin(ControLlmPlugin::ID)) {
            return false;
        }

        $plugin = $panel->getPlugin(ControLlmPlugin::ID);
        if (! $plugin instanceof ControLlmPlugin) {
            return false;
        }

        $user = Auth::user();
        if (! $user instanceof Authenticatable) {
            return false;
        }

        return $plugin->authorize($user, $ability, $record);
    }
}
