<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports\Sources;

use App\Domain\Services\Leads\Close\LostReasons;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Sheets\Exports\ExportRecord;
use App\Domain\Sheets\Exports\ExportScope;
use App\Domain\Workspaces\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Los clientes interesados (los leads), con las palabras de su embudo. Si se eligió un embudo, eso decide quién entra; el que ya está se
 * sigue corrigiendo aunque pase a otro.
 */
final class LeadsSource extends ExportSource
{
    public function columns(ExportScope $scope): array
    {
        $many = LeadPipeline::query()->limit(2)->count() > 1;

        return array_values([
            'created_at' => self::column('created_at', 'datetime', true, title: 'arrived_at'),
            ...self::personColumns(),
            'service' => self::column('service', 'text', Lead::query()->whereNotNull('service')->exists()),
            'stage' => self::column('stage', 'text', true),
            'value' => self::column('value', 'money', true, self::decimals($scope->currency())),
            'owner' => self::column('owner', 'text', true),
            'origin' => self::column('origin', 'text', true),
            'pipeline' => self::column('pipeline', 'text', $many && $scope->pipelineId === null),
            'status' => self::column('status'),
            'temperature' => self::column('temperature'),
            'channel' => self::column('channel'),
            'campaign' => self::column('campaign'),
            'next_step' => self::column('next_step'),
            'next_step_at' => self::column('next_step_at', 'datetime'),
            'won_at' => self::column('won_at', 'datetime'),
            'lost_at' => self::column('lost_at', 'datetime'),
            'lost_reason' => self::column('lost_reason'),
            'url' => self::column('url'),
        ]);
    }

    public function values(ExportScope $scope, array $ids): array
    {
        $leads = Lead::query()->whereIn('id', $ids['lead'] ?? [])->get();
        $people = self::people($leads->pluck('contact_id'));
        $pipelines = LeadPipeline::query()->get()->keyBy('id');
        $main = $pipelines->firstWhere('is_default', true);
        $reasons = LostReasons::for($scope->workspace->id);
        $team = User::query()->whereIn('id', $leads->pluck('owner_id')->filter()->unique()->values()->all())->pluck('name', 'id')->all();
        $out = [];
        foreach ($leads as $lead) {
            $pipeline = $pipelines->get((string) $lead->pipeline_id) ?? $main;
            $source = (array) $lead->source;
            $out[$lead->id] = new ExportRecord([
                'created_at' => self::time($scope, $lead->created_at),
                ...self::person($people[$lead->contact_id] ?? null),
                'service' => $lead->service,
                'stage' => $pipeline?->stage($lead->stage)['label'] ?? $lead->stage,
                'value' => self::money($lead->value_ws),
                'owner' => $team[(string) $lead->owner_id] ?? null,
                'origin' => self::word('imagina_base.origin', $lead->origin),
                'pipeline' => $pipeline?->name,
                'status' => (string) __($lead->won_at !== null ? 'Ganado' : ($lead->lost_at !== null ? 'Perdido' : 'Abierto')),
                'temperature' => self::word('imagina_base.temperature', $lead->temperature),
                'channel' => self::channel($source['channel'] ?? null),
                'campaign' => is_string($source['utm_campaign'] ?? null) ? $source['utm_campaign'] : null,
                'next_step' => $lead->next_step,
                'next_step_at' => self::time($scope, $lead->next_step_at),
                'won_at' => self::time($scope, $lead->won_at),
                'lost_at' => self::time($scope, $lead->lost_at),
                'lost_reason' => $reasons->text($lead->lost_reason_key, $lead->lost_reason),
                'url' => $scope->url('leads?lead='.$lead->publicId()),
            ], $lead->contact_id, $scope->reaches($lead->created_at) && ($scope->pipelineId === null || $scope->pipelineId === ($lead->pipeline_id ?? $main?->id)));
        }

        return $out;
    }

    protected function parts(ExportScope $scope): array
    {
        $query = DB::table('leads')->where('leads.workspace_id', $scope->workspace->id);
        if ($scope->pipelineId !== null) {
            // Un lead de antes de los embudos propios no dice cuál: es del principal.
            $main = LeadPipeline::query()->where('is_default', true)->value('id') === $scope->pipelineId;
            $query->where(fn ($q) => $q->where('leads.pipeline_id', $scope->pipelineId)->when($main, fn ($w) => $w->orWhereNull('leads.pipeline_id')));
        }

        return [['record' => 'lead', 'query' => $query, 'id' => 'leads.id', 'at' => 'leads.created_at', 'contact' => 'leads.contact_id']];
    }
}
