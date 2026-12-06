<?php

declare(strict_types=1);

namespace App\Domain\Home\Http;

use App\Domain\Workspaces\Actions\SaveNavPins;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Support\NavTools;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * PUT /api/w/{workspace}/nav-pins {pins: string[]}: «Fijar en el menú» (0.15.0, docs/diseno/enfoque-v3.md §3). Cualquier
 * miembro (`viewWorkspace`): fija para sí mismo en este espacio de trabajo. Responde lo que quedó fijado.
 */
final class NavPinsController
{
    public function __invoke(Request $request, CurrentWorkspace $current, SaveNavPins $save): JsonResponse
    {
        Gate::authorize('ws.viewWorkspace');
        $data = $request->validate([
            'pins' => ['present', 'array', 'max:'.count(NavTools::KEYS)],
            'pins.*' => ['string', Rule::in(NavTools::KEYS)],
        ]);
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return response()->json(['pins' => $save->handle($current->get(), (string) $user->getKey(), (array) $data['pins'])]);
    }
}
