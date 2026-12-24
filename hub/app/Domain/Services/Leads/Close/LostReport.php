<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Close;

use App\Domain\Flows\Models\Flow;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\BroughtLeads;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * «Por qué se pierden» (0.92.0, docs/diseno/venta-en-el-chat.md §4): cuántos leads y cuánto dinero se fue por cada motivo en el periodo, de qué etapa
 * salieron la mayoría, qué se escribió y cómo iba en el periodo anterior. El dinero es el valor que tenía el lead; los que no tenían uno se
 * cuentan aparte (`no_value`), para no presentar un total que se queda corto. Con el mismo periodo y el mismo embudo de los indicadores, y como
 * ellos: lo que se perdió en otro programa antes de llegar en un archivo no es una pérdida de aquí (`BroughtLeads`).
 */
final class LostReport
{
    /** Desde cuántos perdidos por un motivo, y qué parte de los que tienen uno, vale la pena sugerir algo. */
    public const TIP_MIN = 3;

    public const TIP_SHARE = 0.25;

    /** @return array<string, mixed> */
    public function handle(Workspace $workspace, LeadPipeline $pipeline, CarbonImmutable $from, CarbonImmutable $to, ?string $ownerId = null): array
    {
        $list = LostReasons::for($workspace->id);
        $before = $from->subDays((int) $from->diffInDays($to));
        $rows = $this->lost($workspace->id, $pipeline, $from, $to, $ownerId);
        $previous = $this->lost($workspace->id, $pipeline, $before, $from, $ownerId)->groupBy(fn (object $r) => (string) $r->lost_reason_key);
        $stages = $this->stages($workspace->id, $pipeline, array_values($rows->pluck('id')->map(fn ($id) => (string) $id)->all()));
        $reasons = [];
        foreach ($rows->groupBy(fn (object $r) => (string) $r->lost_reason_key) as $key => $group) {
            $key = (string) $key;
            $reasons[] = ['key' => $key !== '' ? $key : null, 'label' => $key !== '' ? ($list->label($key) ?? $key) : (string) __('Sin clasificar')]
                + self::sum($group) + ['before' => self::sum($previous->get($key) ?? collect()), 'stage' => self::most($group, $stages), 'texts' => self::texts($group)];
        }
        // Los que más cuestan primero; los que no tienen motivo, al final.
        usort($reasons, fn (array $a, array $b) => [$a['key'] === null, (float) $b['value'], $b['count']] <=> [$b['key'] === null, (float) $a['value'], $a['count']]);

        return [
            'on' => $list->on,
            'total' => self::sum($rows),
            'no_value' => $rows->filter(fn (object $r) => $r->value_ws === null)->count(),
            'before' => self::sum($previous->flatten(1)),
            'reasons' => $reasons,
            'to_group' => LostGroups::pending(),
            'tip' => $this->tip($workspace, $reasons),
        ];
    }

    /** @return Collection<int, \stdClass> */
    private function lost(string $workspaceId, LeadPipeline $pipeline, CarbonImmutable $from, CarbonImmutable $to, ?string $ownerId): Collection
    {
        return BroughtLeads::lostHere(DB::table('leads')->where('workspace_id', $workspaceId)
            ->where(fn (Builder $q) => $pipeline->is_default ? $q->where('pipeline_id', $pipeline->id)->orWhereNull('pipeline_id') : $q->where('pipeline_id', $pipeline->id))
            ->when($ownerId !== null, fn (Builder $q) => $q->where('owner_id', $ownerId))
            ->where('lost_at', '>=', $from->utc())->where('lost_at', '<', $to->utc()))
            ->limit(20000)->get(['id', 'lost_reason_key', 'lost_reason', 'value_ws']);
    }

    /**
     * De qué etapa salió cada uno.
     *
     * @param  list<string>  $ids
     * @return array<string, array{key: string, label: string}>
     */
    private function stages(string $workspaceId, LeadPipeline $pipeline, array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (DB::table('lead_activities')->where('workspace_id', $workspaceId)->whereIn('lead_id', $chunk)->where('kind', 'stage')->orderBy('id')->get(['lead_id', 'data']) as $a) {
                $data = json_decode((string) $a->data, true);
                $from = is_array($data) && $pipeline->kindOf((string) ($data['to'] ?? '')) === 'lost' ? $pipeline->stage((string) ($data['from'] ?? '')) : null;
                if ($from !== null) {
                    $out[(string) $a->lead_id] = ['key' => (string) $from['key'], 'label' => (string) $from['label']];
                }
            }
        }

        return $out;
    }

    /**
     * @param  Collection<int, \stdClass>  $rows
     * @return array{count: int, value: string}
     */
    private static function sum(Collection $rows): array
    {
        return ['count' => $rows->count(), 'value' => number_format((float) $rows->sum(fn (object $r) => (float) ($r->value_ws ?? 0)), 2, '.', '')];
    }

    /**
     * @param  Collection<int, \stdClass>  $rows
     * @param  array<string, array{key: string, label: string}>  $stages
     * @return array{key: string, label: string, count: int}|null
     */
    private static function most(Collection $rows, array $stages): ?array
    {
        $count = [];
        foreach ($rows as $r) {
            $stage = $stages[(string) $r->id] ?? null;
            if ($stage !== null) {
                $count[$stage['key']] = ['key' => $stage['key'], 'label' => $stage['label'], 'count' => ($count[$stage['key']]['count'] ?? 0) + 1];
            }
        }
        usort($count, fn (array $a, array $b) => $b['count'] <=> $a['count']);

        return $count[0] ?? null;
    }

    /**
     * Lo que se escribió, los más repetidos primero.
     *
     * @param  Collection<int, \stdClass>  $rows
     * @return list<array{text: string, count: int}>
     */
    private static function texts(Collection $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $text = trim((string) $r->lost_reason);
            if ($text !== '') {
                $plain = LostWords::plain($text);
                $out[$plain] = ['text' => $out[$plain]['text'] ?? $text, 'count' => ($out[$plain]['count'] ?? 0) + 1];
            }
        }
        usort($out, fn (array $a, array $b) => $b['count'] <=> $a['count']);

        return array_slice($out, 0, 5);
    }

    /**
     * Qué se puede hacer, solo si un motivo pesa y lo que se sugiere todavía no está prendido: el seguimiento automático si no vuelven a contestar,
     * y volver a escribirles más adelante si no era el momento.
     *
     * @param  list<array<string, mixed>>  $reasons
     * @return array{reason: string, kind: string, count: int, share: float}|null
     */
    private function tip(Workspace $workspace, array $reasons): ?array
    {
        $known = array_filter($reasons, fn (array $r) => $r['key'] !== null);
        $total = array_sum(array_column($known, 'count'));
        usort($known, fn (array $a, array $b) => $b['count'] <=> $a['count']);
        foreach ($known as $r) {
            if ($r['count'] < self::TIP_MIN || $r['count'] / $total < self::TIP_SHARE) {
                break;
            }
            $kind = match ($r['key']) {
                'no_answer' => AgentSettings::current($workspace->id)->followUpRules()['enabled'] ? null : 'follow_up',
                'timing' => Flow::query()->where('template_key', 'lost_lead_revival')->where('status', 'active')->exists() ? null : 'revival',
                default => null,
            };
            if ($kind !== null) {
                return ['reason' => (string) $r['key'], 'kind' => $kind, 'count' => (int) $r['count'], 'share' => round($r['count'] / $total, 2)];
            }
        }

        return null;
    }
}
