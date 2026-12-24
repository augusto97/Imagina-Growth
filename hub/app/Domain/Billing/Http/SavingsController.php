<?php

declare(strict_types=1);

namespace App\Domain\Billing\Http;

use App\Domain\Billing\Consumption\Savings\SavingGroups;
use App\Domain\Billing\Consumption\Savings\SavingsReport;
use App\Domain\Billing\Consumption\Savings\UseSavingTip;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * «Cómo pagar menos» en Consumo (0.94.0, modulos.md M21). routes/api/consumption.php, dentro de /api/w/{workspace}.
 */
final class SavingsController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET consumption/savings */
    public function show(SavingsReport $report): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');

        $data = $report->handle($this->current->get());
        foreach ($data['tips'] as $i => $tip) {
            if ($tip['key'] === 'split_replies') {
                $data['tips'][$i]['people'] = count($tip['people']); // cuántas personas, no quiénes: no es para señalar a nadie
            }
        }

        return response()->json($data);
    }

    /** POST consumption/savings/{tip} */
    public function use(Request $request, string $tip, UseSavingTip $use): JsonResponse
    {
        Gate::authorize($tip === 'split_replies' ? 'ws.manageInbox' : 'ws.manageMarketing');
        $workspace = $this->current->get();
        /** @var User $user */
        $user = $request->user();
        if ($tip === 'open_chat') {
            $data = $request->validate(['flows' => ['required', 'array', 'max:200'], 'flows.*' => ['string', 'max:40']]);

            return response()->json($use->openChat($workspace, array_values($data['flows']), $user));
        }
        if ($tip === 'split_replies') {
            return response()->json(['told' => $use->tellTeam($workspace, $user)]);
        }
        abort_unless(in_array($tip, [SavingGroups::NEVER_READ, SavingGroups::EMAIL_READERS], true), 404);
        $segment = $use->group($workspace, $tip, $user);

        return response()->json(['group' => ['id' => $segment->publicId(), 'name' => $segment->name]]);
    }
}
