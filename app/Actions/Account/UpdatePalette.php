<?php

namespace App\Actions\Account;

use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * The actor selects a colour palette for the actor's own account only.
 */
class UpdatePalette
{
    public const PALETTES = ['chalk', 'catppuccin', 'nord', 'gruvbox', 'solarized', 'rose-pine'];

    public function handle(User $actor, string $palette): string
    {
        if (! in_array($palette, self::PALETTES, true)) {
            throw ValidationException::withMessages(['palette' => 'This palette does not exist.']);
        }

        $actor->forceFill(['palette' => $palette])->save();

        return $palette;
    }
}
