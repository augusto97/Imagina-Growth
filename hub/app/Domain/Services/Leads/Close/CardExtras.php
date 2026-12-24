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
 * Lo que dice cada tarjeta sin abrirla (0.92.0, docs/diseno/venta-en-el-chat.md §3 a §6), para todas a la vez: los datos que le faltan a su etapa y por
 * qué se perdió (o el motivo que se leyó, para que venga marcado si se pierde).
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
        $out = [];
        foreach ($leads as $lead) {
            $pipeline = $pipelines->get((string) $lead->pipeline_id) ?? $main ?? Pipelines::for($lead);
            $out[$lead->id] = [
                'missing' => array_map(fn (array $f) => $f['label'], $data->missing($lead, $pipeline)),
                'lost_label' => $reasons->label($lead->lost_reason_key),
                'lost_hint' => LostHint::for($lead, $reasons, $pending),
            ];
        }

        return $out;
    }

    /**
     * Lo que le falta a uno solo, con lo que se puede dejar escrito: la ficha y el chat lo completan sin moverlo.
     *
     * @return array{stage: string, label: string, kind: string, fields: list<array<string, mixed>>}|null
     */
    public static function asks(Workspace $workspace, Lead $lead, ?Contact $contact): ?array
    {
        $pipeline = Pipelines::for($lead);
        $stage = $pipeline->stage($lead->stage);
        if ($stage === null || StageAsks::for($pipeline, $lead->stage) === []) {
            return null;
        }
        $fields = AskedData::for($workspace, [$lead], $contact !== null ? collect([$contact->id => $contact]) : null)->missing($lead, $pipeline);

        return $fields === [] ? null : StageNeedsData::present($stage, $fields);
    }
}
