<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Http;

use App\Domain\Services\Leads\Actions\SaveLeadTask;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadTask;
use App\Domain\Services\Leads\Support\LeadTeam;
use App\Domain\Services\Leads\Support\LeadViewer;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Tareas y llamadas de un lead (M18, salen en «Hoy»). Crear, completar o cambiar la
 * fecha; el rol agente solo en sus leads y sin asignarlas a otra persona.
 */
final class LeadTaskController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** POST leads/{lead}/tasks {title, kind, due_at, note?, owner_id?} */
    public function store(Request $request, string $lead, SaveLeadTask $save): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $l = $this->lead($request, $lead);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:'.SaveLeadTask::TITLE_MAX],
            'kind' => ['sometimes', Rule::in(LeadTask::KINDS)],
            'due_at' => ['required', 'date'],
            'note' => ['sometimes', 'nullable', 'string', 'max:'.SaveLeadTask::NOTE_MAX],
            'owner_id' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);
        $who = LeadViewer::panel();
        if (isset($data['owner_id']) && ! $who->seesAll) {
            abort(403, __('Solo un dueño, administrador o mercadeo puede asignar tareas a otra persona.'));
        }
        $task = $save->create(
            $who, $l, $data['title'], now()->parse((string) $data['due_at']), $data['kind'] ?? 'task', $data['note'] ?? null,
            isset($data['owner_id']) ? LeadTeam::find($this->current->get(), (string) $data['owner_id']) : null,
        );

        return response()->json(self::present($task), 201);
    }

    /** PATCH leads/tasks/{task} {status?, due_at?} */
    public function update(Request $request, string $task, SaveLeadTask $save): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $t = LeadTask::findByPublicId($task) ?? abort(404);
        $who = LeadViewer::panel();
        if (! $who->handles($t)) {
            abort(404);
        }
        $data = $request->validate(['status' => ['sometimes', Rule::in(['open', 'done'])], 'due_at' => ['sometimes', 'date']]);
        $save->change($who, $t, $data['status'] ?? null, isset($data['due_at']) ? now()->parse((string) $data['due_at']) : null);

        return response()->json(self::present($t));
    }

    /** @return array<string, mixed> */
    public static function present(LeadTask $t): array
    {
        return [
            'id' => $t->publicId(), 'kind' => $t->kind, 'title' => $t->title, 'note' => $t->note, 'status' => $t->status, 'source' => $t->source, 'outcome' => $t->outcome,
            'due_at' => $t->due_at->toIso8601String(), 'done_at' => $t->done_at?->toIso8601String(),
            'owner_id' => $t->owner_id !== null ? PrefixedId::encode(User::ID_PREFIX, $t->owner_id) : null,
        ];
    }

    private function lead(Request $request, string $publicId): Lead
    {
        $lead = Lead::findByPublicId($publicId) ?? abort(404);
        if (! LeadController::canOpen($lead, (string) $request->user()?->getAuthIdentifier())) {
            abort(404);
        }

        return $lead;
    }
}
