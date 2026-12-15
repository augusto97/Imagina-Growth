<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Http;

use App\Domain\Services\Leads\Queries\SalesPace;
use App\Domain\Services\Leads\Queries\SalesTeamReport;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Equipo de ventas (0.54.0, modulos.md M18): el informe por asesor (solo quien ve todos los contactos) y «Tu ritmo» (cada
 * quien el suyo; el de otra persona, solo quien ve todos los contactos).
 */
final class SalesTeamController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    public function report(Request $request, SalesTeamReport $report): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        Gate::authorize('ws.viewAllContacts');
        $data = $request->validate(['period' => ['nullable', 'string', Rule::in(SalesTeamReport::PERIODS)]]);
        $ws = $this->current->get();
        $period = (string) ($data['period'] ?? 'month');
        $now = CarbonImmutable::now();
        ['from' => $from, 'to' => $to] = SalesTeamReport::range($period, (string) ($ws->timezone ?: 'America/Bogota'), $now);

        return response()->json(['period' => $period] + $report->handle($ws, $from, $to, $now));
    }

    public function pace(Request $request, SalesPace $pace): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $data = $request->validate(['user' => ['nullable', 'string', 'max:40']]);
        $ws = $this->current->get();
        $me = (string) $request->user()?->getAuthIdentifier();
        $userId = $me;
        if (isset($data['user']) && $data['user'] !== 'me') {
            $id = PrefixedId::decode(User::ID_PREFIX, (string) $data['user']);
            if ($id === null) {
                abort(404);
            }
            if ($id !== $me) {
                Gate::authorize('ws.viewAllContacts');
                // Solo una persona de este espacio de trabajo: otra es 404, como cualquier recurso ajeno.
                if (! DB::table('workspace_user')->where('workspace_id', $ws->id)->where('user_id', $id)->exists()) {
                    abort(404);
                }
            }
            $userId = $id;
        }

        return response()->json(['user' => PrefixedId::encode(User::ID_PREFIX, $userId)] + $pace->handle($ws, $userId, CarbonImmutable::now()));
    }
}
