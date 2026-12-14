<?php

declare(strict_types=1);

namespace App\Domain\Billing\Http;

use App\Domain\Billing\Consumption\ConsumptionReport;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * «Consumo» (0.40.0, modulos.md M21): lo que gastó la IA y lo que cobran los proveedores de los mensajes en el mes.
 * routes/api/consumption.php, dentro de /api/w/{workspace}.
 */
final class ConsumptionController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET consumption?month=Y-m — lo de cada persona solo con `manageMembers`; los demás ven lo suyo. */
    public function show(Request $request, ConsumptionReport $report): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $data = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $workspace = $this->current->get();
        $viewer = $request->user();

        return response()->json($report->handle(
            $workspace,
            ConsumptionReport::month($workspace, $data['month'] ?? null),
            $viewer !== null ? (string) $viewer->getAuthIdentifier() : null,
            Gate::allows('ws.manageMembers'),
        ));
    }
}
