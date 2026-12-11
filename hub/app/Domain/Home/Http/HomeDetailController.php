<?php

declare(strict_types=1);

namespace App\Domain\Home\Http;

use App\Domain\Home\Actions\DismissTodayItem;
use App\Domain\Home\Queries\HomeDetail;
use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Lo que se abre desde el Inicio (0.15.0):
 *
 * - `GET home/detail?metric=…&period=…`: los chats o las ventas que forman una cifra (HomeDetail). Los chats piden la
 *   bandeja (`useInbox`); las ventas, ver los tableros, y el nombre del cliente solo a quien ve todos los contactos.
 *   Desde Resultados (0.33.0, R6), `period=range&from=Y-m-d&to=Y-m-d`: las fechas del tablero.
 * - `POST home/today/dismiss {key, reason}` y `DELETE home/today/dismiss {key}`: «No me sirve» y «Deshacer» en «Para
 *   hoy», por persona.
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

    public function dismiss(Request $request, CurrentWorkspace $current, DismissTodayItem $dismiss): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $data = $request->validate([
            'key' => ['required', 'string', 'max:120', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_string($value) || ! DismissTodayItem::dismissible($value)) {
                    $fail(__('Esta sugerencia no se puede descartar.'));
                }
            }],
            'reason' => ['required', Rule::in(DismissTodayItem::REASONS)],
        ]);
        $until = $dismiss->handle($current->get(), (string) $request->user()?->getAuthIdentifier(), (string) $data['key'], (string) $data['reason']);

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
