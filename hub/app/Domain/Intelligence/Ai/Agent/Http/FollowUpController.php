<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Http;

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpPlan;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpResults;
use App\Domain\Intelligence\Ai\Agent\FollowUp\NextFollowUp;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentFollowUp;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * El seguimiento automático (0.73.0, modulos.md M11):
 *
 * - `GET agent/follow-ups?days=30`: lo que logró y con qué canales cuenta el negocio (la parte «Seguimiento» del estudio).
 * - `GET inbox/conversations/{id}/follow-up`: el siguiente de un chat (cuándo y por dónde) o por qué no hay.
 * - `PUT inbox/conversations/{id}/follow-up {active}`: detenerlo o retomarlo en este chat. Lo hace quien puede escribir en
 *   él; vuelve a empezar solo cuando el cliente escribe.
 */
final class FollowUpController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly InboxAccess $access) {}

    public function index(Request $request, FollowUpResults $results): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $days = (int) ($request->validate(['days' => ['nullable', 'integer', Rule::in([7, 30, 90])]])['days'] ?? 30);
        $workspace = $this->current->get();
        $now = CarbonImmutable::now();

        return response()->json(['data' => [
            'days' => $days,
            'enabled' => AgentFollowUp::enabled(AgentConfig::published($workspace->id)),
            'results' => $results->handle($workspace, $now->subDays($days), $now),
            'waiting' => FollowUpResults::waiting(),
            'channels' => FollowUpResults::channels($workspace->id),
        ]]);
    }

    public function show(Request $request, string $conversation): JsonResponse
    {
        return response()->json(['data' => NextFollowUp::for($this->current->get(), $this->access->find($request, $conversation))]);
    }

    public function update(Request $request, string $conversation): JsonResponse
    {
        $c = $this->access->find($request, $conversation);
        $active = (bool) $request->validate(['active' => ['required', 'boolean']])['active'];
        $workspace = $this->current->get();
        $rules = AgentFollowUp::rules(AgentConfig::published($workspace->id), $c);
        $plan = FollowUpPlan::for($workspace, $c, $rules);
        // Solo cambia algo si de verdad cambia: detener el que está en camino o retomar el que se había detenido.
        if ($active ? in_array($plan->stopped, FollowUpPlan::RESUMABLE, true) : $plan->stopped === null) {
            ConversationEvent::record($workspace->id, $c->id, $active ? FollowUpPlan::ON : FollowUpPlan::OFF, InboxAccess::userId($request), $active ? [] : ['reason' => 'cancelled']);
            AgentFollowUp::forget($c, $rules);
            event(new InboxUpdated($workspace->id, $c->publicId(), 'follow_up', $c->assignee_id));
        }

        return response()->json(['data' => NextFollowUp::for($workspace, $c)]);
    }
}
