<?php

declare(strict_types=1);

namespace App\Domain\Flows\Http;

use App\Domain\Flows\Actions\AcceptFlowHealth;
use App\Domain\Flows\Health\FlowHealth;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** El estado de una automatización (0.89.0, docs/diseno/se-mantiene-solo.md §3). Dentro de /api/w/{workspace}. */
final class FlowHealthController
{
    use FindsFlow;

    public function __construct(private readonly CurrentWorkspace $current) {}

    /** POST flows/{flow}/health/accept: «Es normal». `accepted`: cuántas automatizaciones quedaron marcadas. */
    public function accept(Request $request, string $flow, AcceptFlowHealth $accept): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($flow);
        /** @var User $user */
        $user = $request->user();
        $accepted = $accept->handle($this->current->get(), $model, $user->id);

        return response()->json(['accepted' => $accepted, 'health' => FlowHealth::single($this->current->get(), $model)]);
    }
}
