<?php

namespace App\Http\Controllers;

use App\Actions\Account\UpdatePalette;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PreferenceController extends Controller
{
    public function palette(Request $request, UpdatePalette $action): JsonResponse
    {
        $data = $request->validate([
            'palette' => ['required', 'string', Rule::in(UpdatePalette::PALETTES)],
        ]);

        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return response()->json(['palette' => $action->handle($actor, $data['palette'])]);
    }
}
