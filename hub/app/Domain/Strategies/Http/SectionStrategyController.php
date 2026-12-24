<?php

declare(strict_types=1);

namespace App\Domain\Strategies\Http;

use App\Domain\Home\Actions\DismissTodayItem;
use App\Domain\Strategies\Queries\PendingSteps;
use App\Domain\Strategies\Queries\SectionStrategies;
use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Las estrategias dentro de las pantallas (0.20.0, docs/diseno/enfoque-v3.md §2.2 y §2.3), con el permiso de ver
 * estrategias (`viewDashboards`):
 *
 * - `GET sections/{section}/strategies`: las que más ayudan en Conversaciones o Clientes (SectionStrategies).
 * - `POST|DELETE sections/{section}/strategies/{key}/dismiss`: «Ahora no» y «Deshacer», por persona y 30 días.
 * - `GET strategies/pending-steps?screen=`: lo que le falta a cada estrategia prendida que usa esa pantalla
 *   (PendingSteps).
 */
final class SectionStrategyController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    public function index(Request $request, string $section, SectionStrategies $strategies): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');

        return response()->json($strategies->handle($this->current->get(), $this->user($request), $section));
    }

    public function dismiss(Request $request, string $section, string $key, DismissTodayItem $dismiss): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        abort_unless(StrategyRegistry::find($key) !== null, 404);
        $user = $this->user($request) ?? abort(403);
        $until = $dismiss->handle($this->current->get(), (string) $user->getKey(), SectionStrategies::dismissKey($section, $key), 'later', 30);

        return response()->json(['section' => $section, 'strategy' => $key, 'until' => $until->toIso8601String()]);
    }

    public function undo(Request $request, string $section, string $key, DismissTodayItem $dismiss): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        abort_unless(StrategyRegistry::find($key) !== null, 404);
        $user = $this->user($request) ?? abort(403);
        $dismiss->undo($this->current->get(), (string) $user->getKey(), SectionStrategies::dismissKey($section, $key));

        return response()->json(['section' => $section, 'strategy' => $key]);
    }

    public function pending(Request $request, PendingSteps $steps): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $data = $request->validate(['screen' => ['required', Rule::in(PendingSteps::screens())]]);

        return response()->json(['screen' => $data['screen'], 'data' => $steps->forScreen($this->current->get(), (string) $data['screen'])]);
    }

    private function user(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User ? $user : null;
    }
}
