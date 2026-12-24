<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout;

use App\Domain\Agency\Models\AgencyInstall;
use App\Domain\Agency\Models\AgencyRollout;
use App\Domain\Agency\Models\AgencyRolloutClient as Row;
use App\Domain\Agency\Models\AgencyTemplate;
use App\Domain\Agency\Rollout\Pieces\Piece;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cómo va una mejora que se llevó, qué tiene cada cliente de la agencia y a cuántos les falta algo (0.94.0, docs/diseno/para-la-agencia.md §2). Solo
 * para la agencia: un cliente que ya no es suyo no aparece.
 */
final class RolloutView
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly Installs $installs, private readonly RolloutFollow $follow) {}

    /** @return array<string, mixed> */
    public function one(AgencyRollout $rollout): array
    {
        $rows = Row::query()->where('rollout_id', $rollout->id)->orderBy('id')->get();
        $this->follow->settle($rows);
        $names = Workspace::query()->where('account_id', $rollout->account_id)->whereKey($rows->pluck('workspace_id')->unique()->all())->orderBy('name')->pluck('name', 'id');
        $units = $rollout->kind === 'kit' ? $this->unitNames($rollout) : [];
        $clients = [];
        foreach ($names as $id => $name) {
            $own = $rows->where('workspace_id', $id)->values();
            if ($own->isNotEmpty()) {
                $clients[] = ['id' => Workspace::ID_PREFIX.'_'.$id, 'name' => $name, 'pieces' => $own->map(fn (Row $row): array => self::row($row, $units))->all()];
            }
        }
        $shown = $rows->whereIn('workspace_id', $names->keys()->all());

        return $this->head($rollout) + [
            'busy' => $shown->contains(fn (Row $row): bool => $row->doing !== null),
            'counts' => ['total' => $shown->pluck('workspace_id')->unique()->count(), 'doing' => $shown->whereNotNull('doing')->pluck('workspace_id')->unique()->count()]
                + collect([Row::DRAFT, Row::WAITING, Row::LIVE, Row::FAILED, Row::SKIPPED, Row::UNDONE])->mapWithKeys(fn (string $s): array => [$s => $shown->whereNull('doing')->where('status', $s)->pluck('workspace_id')->unique()->count()])->all(),
            // Las que «Publicarla en los que están igual» publicaría.
            'publishable' => $shown->filter(fn (Row $row): bool => $row->doing === null && $row->status === Row::DRAFT && $row->action === Row::UPDATE && ($row->after['own'] ?? false) !== true)->pluck('workspace_id')->unique()->count(),
            'clients' => $clients,
        ];
    }

    /**
     * Los últimos envíos de una plantilla.
     *
     * @return list<array<string, mixed>>
     */
    public function recent(AgencyTemplate $template, int $limit = 5): array
    {
        $rollouts = AgencyRollout::query()->where('template_id', $template->id)->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get();
        $counts = DB::table('agency_rollout_clients')->whereIn('rollout_id', $rollouts->pluck('id')->all())->groupBy('rollout_id', 'status')
            ->selectRaw('rollout_id, status, COUNT(DISTINCT workspace_id) as n, SUM(doing IS NOT NULL) as doing')->get()->groupBy('rollout_id');

        return array_values($rollouts->map(function (AgencyRollout $rollout) use ($counts): array {
            $of = $counts->get($rollout->id, collect());

            return $this->head($rollout) + ['busy' => (int) $of->sum('doing') > 0, 'counts' => $of->mapWithKeys(fn (object $r): array => [(string) $r->status => (int) $r->n])->all()];
        })->all());
    }

    /** @return array<string, mixed> */
    private function head(AgencyRollout $rollout): array
    {
        return [
            'id' => $rollout->publicId(),
            'name' => $rollout->name,
            'kind' => $rollout->kind,
            'version' => $rollout->version,
            'publish' => $rollout->publish,
            'summary' => $rollout->summary ?? [],
            'template' => $rollout->template_id === null ? null : AgencyTemplate::ID_PREFIX.'_'.$rollout->template_id,
            'by' => $rollout->created_by === null ? null : User::query()->whereKey($rollout->created_by)->value('name'),
            'created_at' => $rollout->created_at->toIso8601String(),
            'undo_until' => $rollout->created_at->addDays(AgencyRollout::UNDO_DAYS)->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, string>  $units
     * @return array<string, mixed>
     */
    private static function row(Row $row, array $units): array
    {
        return [
            'unit' => $row->unit, 'kind' => $row->kind, 'action' => $row->action, 'status' => $row->status, 'doing' => $row->doing,
            'piece' => $row->piece_id, 'name' => $row->piece_name ?? $units[$row->unit] ?? null,
            'kept' => $row->kept ?? [], 'notes' => $row->notes ?? [], 'error' => $row->error, 'ask' => $row->ask,
            'ask_text' => $row->ask === null ? null : (string) __('agency_rollout.errors.'.$row->ask),
            'can_undo' => $row->doing === null && $row->canUndo(),
            'can_publish' => $row->doing === null && $row->status === Row::DRAFT && ($row->after['own'] ?? false) !== true,
            'applied_at' => $row->applied_at?->toIso8601String(), 'published_at' => $row->published_at?->toIso8601String(), 'undone_at' => $row->undone_at?->toIso8601String(),
        ];
    }

    /** @return array<string, string> */
    private function unitNames(AgencyRollout $rollout): array
    {
        $version = $rollout->template_id === null ? null : $this->installs->version($rollout->template_id, $rollout->version);

        return $version === null ? [] : array_map(fn (array $b): string => (string) ($b['name'] ?? ''), TemplateUnits::of($version->payload));
    }

    /**
     * Lo que un cliente tiene de la agencia, en qué versión y si lo cambió.
     *
     * @return list<array<string, mixed>>
     */
    public function client(Workspace $workspace, string $accountId): array
    {
        $installs = AgencyInstall::query()->ofAccount($accountId)->where('workspace_id', $workspace->id)->orderBy('created_at')->get();
        if ($installs->isEmpty()) {
            return [];
        }
        $templates = AgencyTemplate::query()->whereKey($installs->pluck('template_id')->unique()->all())->get(['id', 'name', 'kind', 'version', 'source_workspace_id'])->keyBy('id');
        $checks = $this->installs->check($installs->values(), collect([$workspace->id => $workspace]));
        $open = Row::query()->where('workspace_id', $workspace->id)->whereIn('status', [Row::DRAFT, Row::WAITING])->orderBy('id')->get()->keyBy(fn (Row $r): string => $r->kind.'|'.$r->piece_id);

        return $this->current->run($workspace, function () use ($workspace, $installs, $templates, $checks, $open): array {
            $out = [];
            foreach ($installs as $install) {
                $template = $templates->get($install->template_id);
                if ($template === null) {
                    continue;
                }
                $check = $checks[$install->id] ?? Installs::CHECKING;
                $piece = Piece::of($install->kind);
                $model = $check === Installs::GONE || $install->piece_id === null ? null : $piece->find($install->piece_id);
                $row = $open->get($install->kind.'|'.$install->piece_id);
                $out[] = [
                    'template' => ['id' => $template->publicId(), 'name' => $template->name, 'kind' => $template->kind, 'version' => $template->version],
                    'unit' => $install->unit, 'kind' => $install->kind, 'piece' => $model === null ? null : ['id' => $install->piece_id, 'name' => $piece->name($model)],
                    'version' => $install->version,
                    'state' => match (true) {
                        $model === null => 'deleted',
                        $install->detached_at !== null => RolloutTable::DETACHED,
                        $row !== null => $row->status === Row::WAITING ? RolloutTable::WAITING : RolloutTable::DRAFT,
                        $install->version < $template->version => 'behind',
                        default => RolloutTable::CURRENT,
                    },
                    'changed' => $check === Installs::CHANGED,
                    'origin' => $template->source_workspace_id === $workspace->id,
                ];
            }

            return $out;
        });
    }

    /**
     * «3 clientes tienen una versión anterior de Recordatorio de cita»: las plantillas con algo por llevar. Sin comparar ninguna pieza entera: solo
     * si sigue existiendo.
     *
     * @param  list<string>  $accountIds
     * @return list<array{id: string, name: string, kind: string, version: int, clients: int}>
     */
    public function outdated(array $accountIds): array
    {
        $behind = array_filter(array_map(fn (array $at): int => $at['behind'], $this->standing($accountIds, onlyBehind: true)));
        $templates = AgencyTemplate::query()->whereKey(array_keys($behind))->orderBy('name')->get(['id', 'name', 'kind', 'version']);

        return array_values($templates->map(fn (AgencyTemplate $t): array => ['id' => $t->publicId(), 'name' => $t->name, 'kind' => $t->kind, 'version' => $t->version, 'clients' => $behind[$t->id]])->sortByDesc('clients')->all());
    }

    /**
     * En cuántos clientes está cada plantilla y a cuántos les falta la última versión. No cuentan los que siguen por su lado ni los que la borraron.
     *
     * @param  list<string>  $accountIds
     * @return array<string, array{clients: int, behind: int}> plantilla => sus cuentas
     */
    public function standing(array $accountIds, bool $onlyBehind = false): array
    {
        $rows = AgencyInstall::query()->select('agency_installs.*', 't.version as latest')->join('agency_templates as t', 't.id', '=', 'agency_installs.template_id')
            ->join('workspaces as w', fn ($j) => $j->on('w.id', 'agency_installs.workspace_id')->on('w.account_id', 'agency_installs.account_id'))
            ->whereIn('agency_installs.account_id', $accountIds)->where('w.status', '!=', 'closed')->whereNull('agency_installs.detached_at')
            ->when($onlyBehind, fn ($q) => $q->whereColumn('agency_installs.version', '<', 't.version'))->limit(5000)->get();
        if ($rows->isEmpty()) {
            return [];
        }
        $alive = PieceStamps::alive($rows);
        // Lo que ya va en camino, o ya le llegó y espera a que la publiquen, no se pide otra vez.
        $key = fn (object $r): string => $r->template_id.'|'.$r->workspace_id.'|'.$r->unit;
        $busy = DB::table('agency_rollout_clients as c')->join('agency_rollouts as r', 'r.id', '=', 'c.rollout_id')->join('agency_templates as t', 't.id', '=', 'r.template_id')
            ->whereIn('c.workspace_id', $rows->pluck('workspace_id')->unique()->all())
            ->where(fn ($q) => $q->whereNotNull('c.doing')->orWhere(fn ($w) => $w->whereIn('c.status', [Row::DRAFT, Row::WAITING])->whereColumn('r.version', '>=', 't.version')))
            ->get(['r.template_id', 'c.workspace_id', 'c.unit'])->mapWithKeys(fn (object $r): array => [$key($r) => true]);
        $count = fn (Collection $list): int => $list->pluck('workspace_id')->unique()->count();

        return $rows->filter(fn (AgencyInstall $i): bool => isset($alive[$i->id]))->groupBy('template_id')->map(fn (Collection $list): array => ['clients' => $count($list),
            'behind' => $count($list->filter(fn (AgencyInstall $i): bool => $i->version < (int) $i->getAttribute('latest') && ! isset($busy[$key($i)])))])->all();
    }
}
