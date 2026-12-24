<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Close;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Collection;

/**
 * Lo que dice cada tarjeta sin abrirla (0.92.0, docs/diseno/venta-en-el-chat.md §3 a §6), para todas a la vez: en qué va, los datos que le faltan a su
 * etapa, la tarea o la llamada que sigue, si nadie quedó de hacer nada y por qué se perdió (o el motivo que se leyó, para que venga marcado si se pierde).
 * Un tablero de 250 tarjetas hace las mismas consultas que uno de cinco.
 */
final class CardExtras
{
    /**
     * @param  Collection<int, Lead>  $leads
     * @param  Collection<string, Contact>  $contacts
     * @return array<string, array<string, mixed>> por el id del lead
     */
    public static function for(Workspace $workspace, Collection $leads, Collection $contacts): array
    {
        if ($leads->isEmpty()) {
            return [];
        }
        $pipelines = LeadPipeline::query()->get()->keyBy('id');
        $main = $pipelines->firstWhere('is_default', true);
        $pending = LeadPending::for($leads);
        $data = AskedData::for($workspace, $leads, $contacts, $pending);
        $reasons = LostReasons::for($workspace->id);
        $line = new StatusLine($workspace, $pending);
        $idle = IdleLeads::among($workspace->id, $leads);
        $out = [];
        foreach ($leads as $lead) {
            $pipeline = $pipelines->get((string) $lead->pipeline_id) ?? $main ?? Pipelines::for($lead);
            $out[$lead->id] = [
                'missing' => array_map(fn (array $f) => $f['label'], $data->missing($lead, $pipeline)),
                'status' => $line->for($lead),
                'task' => ($task = $pending->task($lead)) === null ? null : ['title' => $task->title, 'due_at' => $task->due_at?->toIso8601String()],
                'idle' => isset($idle[$lead->id]),
                'lost_label' => $reasons->label($lead->lost_reason_key),
                'lost_hint' => LostHint::for($workspace, $lead, $reasons, $pending),
            ];
        }

        return $out;
    }

    /**
     * Lo de uno solo, para la ficha y el chat: lo mismo que su tarjeta y, además, lo que le falta con lo que se puede dejar escrito (`asks`), para
     * completarlo ahí sin moverlo.
     *
     * @return array<string, mixed>
     */
    public static function one(Workspace $workspace, Lead $lead, ?Contact $contact = null): array
    {
        $pipeline = Pipelines::for($lead);
        $pending = LeadPending::for([$lead]);
        $reasons = LostReasons::for($workspace->id);
        $stage = $pipeline->stage($lead->stage);
        $fields = $stage === null || StageAsks::for($pipeline, $lead->stage) === [] ? []
            : AskedData::for($workspace, [$lead], $contact !== null ? collect([$contact->id => $contact]) : null, $pending)->missing($lead, $pipeline);

        return [
            'status' => (new StatusLine($workspace, $pending))->for($lead),
            'idle' => IdleLeads::among($workspace->id, collect([$lead])) !== [],
            'missing' => array_column($fields, 'label'),
            'asks' => $stage === null || $fields === [] ? null : StageNeedsData::present($stage, $fields),
            'lost_label' => $reasons->label($lead->lost_reason_key),
            'lost_hint' => LostHint::for($workspace, $lead, $reasons, $pending),
        ];
    }
}
