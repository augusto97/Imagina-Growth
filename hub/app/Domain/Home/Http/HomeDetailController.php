<?php

declare(strict_types=1);

namespace App\Domain\Home\Http;

use App\Domain\Home\Actions\DismissTodayItem;
use App\Domain\Home\Brief\BriefContext;
use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Brief\BriefSources;
use App\Domain\Home\Queries\HomeDetail;
use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Lo que se abre desde el Inicio (0.15.0):
 *
 * - `GET home/detail?metric=…&period=…`: los chats o las ventas que forman una cifra (HomeDetail). Los chats piden la
 *   bandeja (`useInbox`); las ventas, ver los tableros, y el nombre del cliente solo a quien ve todos los contactos.
 *   Desde Resultados (0.33.0, R6), `period=range&from=Y-m-d&to=Y-m-d`: las fechas del tablero.
 * - `POST home/today/dismiss {key, reason}` y `DELETE home/today/dismiss {key}`: «Más tarde», «Ya lo hice» o «No me interesa» en un
 *   punto de «Para hoy», y «Deshacer», por persona. El punto dice si se puede quitar (0.89.0).
 */
final class HomeDetailController
{
    public function show(Request $request, CurrentWorkspace $current, HomeDetail $detail): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $data = $request->validate([
            'metric' => ['required', Rule::in([...HomeDetail::CHAT_METRICS, ...HomeDetail::SALES_METRICS])],
            'period' => ['nullable', Rule::in(HomeDetail::PERIODS)],
            // Resultados (0.33.0, R6): las fechas del tablero, con el día final incluido.
            'from' => ['required_if:period,range', 'nullable', 'date_format:Y-m-d'],
            'to' => ['required_if:period,range', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            // «Ver los pedidos» de una estrategia (0.34.0, A7).
            'strategy' => ['required_if:metric,strategy_sales', 'nullable', Rule::in(array_map(fn ($d) => $d->key, StrategyRegistry::all()))],
        ]);
        if (in_array($data['metric'], HomeDetail::CHAT_METRICS, true)) {
            Gate::authorize('ws.useInbox');
        }
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $range = ($data['period'] ?? null) === 'range' ? ['from' => (string) $data['from'], 'to' => (string) $data['to']] : null;

        return response()->json($detail->handle($current->get(), $user, (string) $data['metric'], (string) ($data['period'] ?? 'month'), Gate::allows('ws.viewAllContacts'), $range,
            $data['metric'] === 'strategy_sales' ? (string) $data['strategy'] : null));
    }

    public function dismiss(Request $request, CurrentWorkspace $current, DismissTodayItem $dismiss, BriefSources $sources): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $data = $request->validate(['key' => ['required', 'string', 'max:120'], 'reason' => ['required', Rule::in(DismissTodayItem::REASONS)]]);
        $ws = $current->get();
        $userId = (string) $request->user()?->getAuthIdentifier();
        $points = $sources->points($ws, BriefContext::for($ws, $current->role() ?? WorkspaceRole::Viewer, $userId));
        $point = array_values(array_filter($points, fn (BriefPoint $p) => $p->key === $data['key']))[0] ?? null;
        if ($point?->dismissible !== true) {
            throw ValidationException::withMessages(['key' => $point === null ? __('Este punto ya no está en tu lista.') : __('Este punto se quita solo cuando se arregla.')]);
        }
        $until = $dismiss->handle($ws, $userId, (string) $data['key'], (string) $data['reason']);

        return response()->json(['key' => $data['key'], 'until' => $until->toIso8601String()]);
    }

    public function undo(Request $request, CurrentWorkspace $current, DismissTodayItem $dismiss): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $data = $request->validate(['key' => ['required', 'string', 'max:120']]);
        $dismiss->undo($current->get(), (string) $request->user()?->getAuthIdentifier(), (string) $data['key']);

        return response()->json(['key' => $data['key']]);
    }
}
