<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Http;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Calls\Models\Call;
use App\Domain\Services\Leads\Brief\UpdateLeadBrief;
use App\Domain\Services\Leads\Close\Outcomes;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadSettings;
use App\Domain\Services\Leads\Models\LeadTask;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * «¿Cómo te fue?» (0.92.0, `Close\Outcomes`): qué se pregunta al terminar una tarea o una llamada de WhatsApp, y lo que se contestó. Cada persona, en sus
 * tareas y en las llamadas que hizo o contestó ella; quien ve todos los contactos, en las tareas de todos.
 */
final class LeadOutcomeController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET leads/outcome?task=ltk_…|call=call_… → `ask`, o null si aquí no se pregunta (apagado, o no hay a quién seguir). */
    public function show(Request $request): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $data = $request->validate(['task' => ['required_without:call', 'string', 'max:40'], 'call' => ['required_without:task', 'string', 'max:40']]);
        [$task, $call] = $this->thing(isset($data['task']) ? 'task:'.$data['task'] : 'call:'.$data['call'], $request);
        $workspace = $this->current->get();
        $lead = $task?->lead_id !== null ? Lead::query()->find($task->lead_id) : null;
        $contact = $task?->contact_id !== null ? Contact::query()->find($task->contact_id) : null;
        if ($task === null || $contact === null || ! LeadSettings::for($workspace->id)->ask_outcome) {
            return response()->json(['ask' => null]);
        }
        $name = $contact->displayName();

        return response()->json(['ask' => [
            'key' => $call !== null ? 'call:'.$call->publicId() : 'task:'.$task->publicId(),
            'kind' => $task->kind,
            'title' => $call !== null ? null : $task->title,
            'person' => ['id' => $contact->publicId(), 'name' => $name !== '' ? $name : null],
            'lead' => $lead !== null && LeadController::canOpen($lead, $this->userId($request)) ? $lead->publicId() : null,
            'outcome' => $task->outcome ?? ($call !== null ? Outcomes::known($call) : null),
            'known' => $call !== null,
            'misses' => Outcomes::misses($task),
            'again' => Outcomes::again($workspace),
        ]]);
    }

    /** POST leads/outcome {key, outcome?, note?, next?, at?} */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $data = $request->validate([
            'key' => ['required', 'string', 'max:60'],
            'outcome' => ['nullable', Rule::in(LeadTask::OUTCOMES)],
            'note' => ['nullable', 'string', 'max:'.Outcomes::NOTE_MAX],
            'next' => ['nullable', Rule::in(Outcomes::NEXT)],
            'at' => ['nullable', 'date', 'after:-1 day', 'before:+1 year'],
        ]);
        [$task, $call] = $this->thing($data['key'], $request);
        abort_if($task === null, 422, __('Esta persona ya no tiene una venta abierta.'));
        $told = Outcomes::tell($this->current->get(), $task, $data['outcome'] ?? ($call !== null ? Outcomes::known($call) : null), isset($data['note']) ? trim((string) $data['note']) : null,
            $data['next'] ?? null, isset($data['at']) ? CarbonImmutable::parse((string) $data['at']) : null, $this->userId($request));

        return response()->json(['task' => LeadTaskController::present($told['task']), 'next' => $told['next'] !== null ? LeadTaskController::present($told['next']) : null]);
    }

    /**
     * La tarea, o la llamada como tarea si la persona tiene una venta abierta que quien pregunta puede abrir.
     *
     * @return array{0: LeadTask|null, 1: Call|null}
     */
    private function thing(string $key, Request $request): array
    {
        $me = $this->userId($request);
        [$kind, $id] = array_pad(explode(':', $key, 2), 2, '');
        if ($kind === 'task') {
            $task = LeadTask::findByPublicId($id) ?? abort(404);
            abort_unless(Gate::allows('ws.viewAllContacts') || $task->owner_id === $me, 404);

            return [$task, null];
        }
        $call = $kind === 'call' ? Call::findByPublicId($id) : null;
        abort_if($call === null || ! in_array($me, [$call->placed_by, $call->answered_by], true), 404);
        $lead = $call->isEnded() && $call->contact_id !== null ? UpdateLeadBrief::openLead($call->contact_id) : null;

        return [$lead !== null && LeadController::canOpen($lead, $me) ? Outcomes::fromCall($call, $lead, $me) : null, $call];
    }

    private function userId(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }
}
