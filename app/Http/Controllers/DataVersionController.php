<?php

namespace App\Http\Controllers;

use App\Services\DataVersion;
use Filament\Facades\Filament;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The value an open page compares with the one it last saw, to know when to
 * refresh itself (filament.live-refresh).
 */
class DataVersionController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        // The panel's own rule, since this sits outside it: a deactivated account is told nothing.
        abort_unless($request->user()->canAccessPanel(Filament::getDefaultPanel()), 403);

        return response()->json(['version' => DataVersion::current()]);
    }
}
