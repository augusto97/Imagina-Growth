<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Watches;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Flows\Watches\WatchedMoment;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\BroughtLeads;
use App\Domain\Services\Leads\Support\LeadEvents;
use App\Domain\Services\Leads\Support\StageRules;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Un lead abierto que lleva días en la misma etapa (0.93.0). Cuenta desde que llegó a ella (`leads.stage_changed_at`), como la marca «quieto»
 * del embudo (`StageRules::since`): moverlo a otra vuelve a contar. El ganado y el perdido ya no esperan nada, y el que vino en un archivo de otro
 * programa empieza a contar cuando alguien lo mueve aquí (`BroughtLeads::movedHere`).
 */
final class LeadInStage implements WatchedMoment
{
    public const KEY = 'lead_in_stage';

    public function __construct(private readonly Entitlements $entitlements) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function subject(): string
    {
        return 'lead';
    }

    public function direction(): string
    {
        return self::AFTER;
    }

    public function span(): array
    {
        return ['units' => ['hours', 'days'], 'min' => 3600, 'max' => StageRules::STALE_MAX * 86400, 'value' => 3, 'unit' => 'days'];
    }

    public function businessHours(): bool
    {
        return true;
    }

    public function available(Workspace $workspace): bool
    {
        return $this->entitlements->allows($workspace, 'services');
    }

    /** `stages`: solo los de esas etapas, cada una con su embudo (`lpl_…:proposal`); vacío, cualquier etapa abierta. */
    public function settings(Workspace $workspace, array $raw, array &$errors): array
    {
        $stages = [];
        $open = array_merge(...array_values(self::open($workspace)) ?: [[]]);
        foreach ((array) ($raw['stages'] ?? []) as $stage) {
            if (! is_string($stage) || ! in_array($stage, $open, true)) {
                $errors['stages'] = __('Una de las etapas que elegiste ya no existe o ya es de las que cierran la venta.');

                continue;
            }
            $stages[] = $stage;
        }
        sort($stages);

        return ['stages' => array_values(array_unique($stages))];
    }

    public function choices(Workspace $workspace): array
    {
        $pipelines = self::pipelines($workspace);
        $out = [];
        foreach ($pipelines as $pipeline) {
            foreach ($pipeline->stages as $stage) {
                if ($stage['kind'] === 'open') {
                    $out[] = ['value' => $pipeline->publicId().':'.$stage['key'], 'label' => count($pipelines) > 1 ? $pipeline->name.': '.$stage['label'] : (string) $stage['label']];
                }
            }
        }

        return ['stages' => $out];
    }

    public function alongside(Workspace $workspace): array
    {
        return [];
    }

    public function data(): array
    {
        return ['lead'];
    }

    public function like(): string
    {
        return 'lead.created';
    }

    public function waiting(Workspace $workspace, array $settings, ?array $only = null): Builder
    {
        $query = DB::table('leads')->where('leads.workspace_id', $workspace->id)->whereNull('leads.won_at')->whereNull('leads.lost_at')->whereNotNull('leads.stage_changed_at');
        ContactRelationship::onlyBusiness($query, 'leads.contact_id');
        BroughtLeads::movedHere($query);
        $chosen = array_filter((array) ($settings['stages'] ?? []), is_string(...));
        $pipelines = self::open($workspace);
        $groups = $keys = [];
        foreach ($pipelines as $pipeline => $stages) {
            $groups[$pipeline] = array_values(array_map(fn (string $stage): string => explode(':', $stage, 2)[1], $chosen === [] ? $stages : array_intersect($stages, $chosen)));
            $keys = [...$keys, ...$groups[$pipeline]];
        }
        // Por el índice de la etapa; con una etapa borrada no entra nadie.
        $query->whereIn('leads.stage', array_values(array_unique($keys)));
        if ($chosen !== []) {
            $main = array_key_first($pipelines);
            $query->where(function (Builder $q) use ($groups, $main): void {
                foreach (array_filter($groups) as $pipeline => $stages) {
                    $q->orWhere(fn (Builder $w) => $w->whereIn('leads.stage', $stages)
                        ->where(fn (Builder $p) => $p->where('leads.pipeline_id', $pipeline)->when($pipeline === $main, fn (Builder $d) => $d->orWhereNull('leads.pipeline_id'))));
                }
            });
        }
        if ($only !== null) {
            $query->whereIn('leads.id', $only);
        }

        return $query->select(['leads.id as thing_id', 'leads.contact_id', 'leads.stage_changed_at as since', 'leads.site_id'])->selectRaw('NULL AS born');
    }

    public function props(Workspace $workspace, array $ids): array
    {
        $main = array_key_first(self::open($workspace));
        $out = [];
        foreach (Lead::query()->whereKey($ids)->get() as $lead) {
            $pipeline = $lead->pipeline_id ?? $main;
            $out[$lead->id] = LeadEvents::props($workspace, $lead) + ['stage' => $lead->stage, 'pipeline_id' => $pipeline !== null ? PrefixedId::encode(LeadPipeline::ID_PREFIX, $pipeline) : null];
        }

        return $out;
    }

    public function words(string $time): string
    {
        return __('un lead lleve :time en la misma etapa', ['time' => $time]);
    }

    public function why(string $time): string
    {
        return __('Llevaba :time en la misma etapa', ['time' => $time]);
    }

    public function ended(Workspace $workspace, string $thing, CarbonImmutable $since): ?array
    {
        $row = DB::table('leads')->where('workspace_id', $workspace->id)->where('id', $thing)->first(['won_at', 'lost_at', 'stage_changed_at']);
        if ($row === null) {
            return null;
        }

        return match (true) {
            $row->won_at !== null => ['won', (string) $row->won_at],
            $row->lost_at !== null => ['lost', (string) $row->lost_at],
            $row->stage_changed_at !== null && $row->stage_changed_at > $since->utc()->toDateTimeString() => ['stage_moved', (string) $row->stage_changed_at],
            default => null,
        };
    }

    /**
     * Las etapas abiertas de cada embudo, como se guardan al elegirlas; el principal, de primero.
     *
     * @return array<string, list<string>>
     */
    private static function open(Workspace $workspace): array
    {
        $out = [];
        foreach (self::pipelines($workspace) as $pipeline) {
            foreach ($pipeline->stages as $stage) {
                if ($stage['kind'] === 'open') {
                    $out[$pipeline->id][] = $pipeline->publicId().':'.$stage['key'];
                }
            }
        }

        return $out;
    }

    /** @return list<LeadPipeline> el principal, de primero */
    private static function pipelines(Workspace $workspace): array
    {
        return array_values(LeadPipeline::query()->where('workspace_id', $workspace->id)->orderByDesc('is_default')->orderBy('created_at')->get()->all());
    }
}
