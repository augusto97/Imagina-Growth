<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout;

use App\Domain\Agency\Models\AgencyInstall;
use App\Domain\Agency\Models\AgencyRollout;
use App\Domain\Agency\Models\AgencyRolloutClient as Row;
use App\Domain\Agency\Models\AgencyTemplate;
use App\Domain\Agency\Models\AgencyTemplateVersion;
use App\Domain\Agency\Rollout\Pieces\Piece;
use App\Domain\Segments\Models\Segment;
use App\Domain\Segments\Queries\SegmentUsage;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Collection;

/**
 * La tabla antes de tocar nada (0.94.0, docs/diseno/para-la-agencia.md §2): cada cliente de la agencia y qué pasaría en él. No cambia nada.
 *
 * Doscientos clientes salen con las mismas consultas que cinco; lo único que cuesta por cliente es comparar entera una pieza que se movió, y eso
 * tiene un tope de tiempo: lo que falte sale como `checking` y la pantalla vuelve a preguntar.
 *
 * @phpstan-import-type Found from Lookalikes
 *
 * @phpstan-type Unit array{unit: string, kind: string, name: string, state: string, why: string|null, version: int|null, changed: bool, own: bool, deleted: bool, piece: string|null, maybe: array{id: string, name: string}|null, rollout: string|null, uses: string|null}
 */
final class RolloutTable
{
    /** Tiene una versión anterior y nadie la cambió. */
    public const UPDATE = 'update';

    /** Tiene una anterior y el cliente la cambió. */
    public const CHANGED = 'changed';

    public const MISSING = 'missing';

    public const CURRENT = 'current';

    /** Ya le llegó y falta publicarla. */
    public const DRAFT = 'draft';

    public const WAITING = 'waiting';

    /** Se está llevando ahora. */
    public const RUNNING = 'running';

    public const BLOCKED = 'blocked';

    /** «Que siga por su lado». */
    public const DETACHED = 'detached';

    /** Una copia de antes, igual a la plantilla: se propone unirla. */
    public const LOOKALIKE = 'lookalike';

    public const CHECKING = 'checking';

    /** Cuál se dice de un cliente con varias piezas (un kit): la que más pide mirar. */
    private const FIRST = [self::RUNNING, self::CHECKING, self::CHANGED, self::UPDATE, self::LOOKALIKE, self::DRAFT, self::WAITING, self::MISSING, self::CURRENT, self::DETACHED, self::BLOCKED];

    public function __construct(
        private readonly TemplateVersions $versions,
        private readonly Installs $installs,
        private readonly Lookalikes $lookalikes,
        private readonly ClientGates $gates,
        private readonly RolloutFollow $follow,
    ) {}

    /**
     * @param  Collection<int, Workspace>|null  $only  solo esos clientes
     * @return array{units: list<array{unit: string, kind: string, name: string}>, clients: list<array<string, mixed>>, changes: list<array<string, mixed>>, checking: bool}
     */
    public function of(AgencyTemplate $template, ?Collection $only = null, float $seconds = Installs::SECONDS): array
    {
        $version = $this->versions->current($template);
        $units = TemplateUnits::of($version->payload);
        $workspaces = ($only ?? self::clients($template->account_id))->filter(fn (Workspace $w): bool => ! WorkspaceClosure::isClosed($w))->keyBy('id');
        $until = microtime(true) + $seconds;

        $rows = $this->rows($template, $workspaces, $until);
        $installs = AgencyInstall::query()->ofAccount($template->account_id)->where('template_id', $template->id)->whereIn('workspace_id', $workspaces->keys()->all())->get();
        $checks = $this->installs->check($installs->whereNull('detached_at')->values(), $workspaces, max(0.0, $until - microtime(true)));
        $by = $installs->groupBy('unit')->map(fn (Collection $list): Collection => $list->keyBy('workspace_id'));
        $campaigns = array_values(array_filter($installs->where('kind', 'campaign')->map(fn (AgencyInstall $i): ?string => PrefixedId::decode(Piece::PREFIXES['campaign'], (string) $i->piece_id))->all()));
        $this->gates->load($workspaces, $campaigns);
        $all = $version->number === 1 ? collect([$version]) : AgencyTemplateVersion::query()->where('template_id', $template->id)->orderByDesc('number')->get(['id', 'template_id', 'number', 'parts']);

        $out = [];
        foreach ($units as $unit => $bundle) {
            $unit = (string) $unit;
            $has = $by->get($unit, collect());
            $free = $workspaces->filter(fn (Workspace $w): bool => ! $has->has($w->id) && ! isset($rows[$w->id.'|'.$unit]['running']));
            $found = $this->lookalikes->find($template, $all, $unit, $bundle, $free, $until);
            foreach ($workspaces as $workspace) {
                $install = $has->get($workspace->id);
                $out[$workspace->id][] = $this->unit($unit, $bundle, $workspace, $version->number, $install, $checks[$install->id ?? ''] ?? null, $rows[$workspace->id.'|'.$unit] ?? [], $found, array_key_exists($workspace->id, $found));
            }
        }
        $out = self::inUse($out);
        $clients = [];
        foreach ($workspaces as $workspace) {
            $clients[] = self::client($workspace, $template, $out[$workspace->id] ?? []);
        }

        return [
            'units' => array_values(array_map(fn (string $unit, array $b): array => ['unit' => $unit, 'kind' => (string) $b['kind'], 'name' => (string) ($b['name'] ?? '')], array_map(strval(...), array_keys($units)), $units)),
            'clients' => $clients,
            'changes' => $this->changes($template, $version, $units, $installs, $clients),
            'checking' => array_any($clients, fn (array $c): bool => array_any($c['units'], fn (array $u): bool => $u['state'] === self::CHECKING)),
        ];
    }

    /**
     * Los clientes de la agencia.
     *
     * @return Collection<int, Workspace>
     */
    public static function clients(string $accountId): Collection
    {
        return Workspace::query()->where('account_id', $accountId)->orderBy('name')->get()->toBase();
    }

    /**
     * Lo que hay en la cola o por publicar, por cliente y pieza.
     *
     * @param  Collection<string, Workspace>  $workspaces
     * @return array<string, array{running?: string, open?: Row, version?: int}>
     */
    private function rows(AgencyTemplate $template, Collection $workspaces, float $until): array
    {
        $rows = Row::query()->whereIn('rollout_id', AgencyRollout::query()->where('template_id', $template->id)->select('id'))->whereIn('workspace_id', $workspaces->keys()->all())
            ->where(fn ($q) => $q->whereNotNull('doing')->orWhereIn('status', [Row::DRAFT, Row::WAITING]))->orderBy('id')->get();
        $this->follow->settle($rows, max(0.0, min(1.0, $until - microtime(true))));
        $versions = $rows->isEmpty() ? collect() : AgencyRollout::query()->whereKey($rows->pluck('rollout_id')->unique()->all())->pluck('version', 'id');
        $out = [];
        foreach ($rows as $row) {
            $key = $row->workspace_id.'|'.$row->unit;
            if ($row->doing !== null) {
                $out[$key]['running'] = $row->rollout_id;
            } elseif (in_array($row->status, [Row::DRAFT, Row::WAITING], true)) {
                $out[$key]['open'] = $row;
                $out[$key]['version'] = (int) $versions->get($row->rollout_id);
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $bundle
     * @param  array{running?: string, open?: Row, version?: int}  $rows
     * @param  array<string, Found|null>  $found
     * @param  bool  $unread  hay una que se parece y todavía no se ha comparado
     * @return Unit
     */
    private function unit(string $unit, array $bundle, Workspace $workspace, int $current, ?AgencyInstall $install, ?string $check, array $rows, array $found, bool $unread): array
    {
        $out = ['unit' => $unit, 'kind' => (string) $bundle['kind'], 'name' => (string) ($bundle['name'] ?? ''), 'state' => self::MISSING, 'why' => null, 'version' => $install?->version,
            'changed' => $check === Installs::CHANGED, 'own' => false, 'deleted' => false, 'piece' => $install?->piece_id, 'maybe' => null, 'rollout' => null, 'uses' => null];
        if (isset($rows['running'])) {
            return ['state' => self::RUNNING, 'rollout' => AgencyRollout::ID_PREFIX.'_'.$rows['running']] + $out;
        }
        if ($install?->detached_at !== null) {
            return ['state' => self::DETACHED] + $out;
        }
        $campaign = $install !== null && $install->kind === 'campaign' ? PrefixedId::decode(Piece::PREFIXES['campaign'], (string) $install->piece_id) : null;
        if ($install !== null && $check !== Installs::GONE) {
            $open = $rows['open'] ?? null;
            if ($install->version >= $current) {
                // Lo que espera a que la publiquen ya está en su cuenta: no vuelve a salir para llevar.
                return $open !== null ? ['state' => $open->status === Row::WAITING ? self::WAITING : self::DRAFT, 'rollout' => AgencyRollout::ID_PREFIX.'_'.$open->rollout_id] + $out : ['state' => self::CURRENT] + $out;
            }
            if ($open !== null && ($rows['version'] ?? 0) >= $current) {
                // Espera de este lado porque la están usando: ya se decidió llevársela.
                return ['state' => self::DRAFT, 'rollout' => AgencyRollout::ID_PREFIX.'_'.$open->rollout_id] + $out;
            }
            $why = $this->gates->why($workspace, $bundle, true, $campaign);

            return ['state' => $why !== null ? self::BLOCKED : match ($check) {
                Installs::CHANGED => self::CHANGED,
                Installs::SAME => self::UPDATE,
                default => self::CHECKING,
            }, 'why' => $why] + $out;
        }
        $deleted = $install !== null;
        $held = $rows['open'] ?? null;
        if ($held !== null && ! $deleted) {
            return ['state' => self::DRAFT, 'rollout' => AgencyRollout::ID_PREFIX.'_'.$held->rollout_id] + $out;
        }
        $like = $found[$workspace->id] ?? null;
        $why = $this->gates->why($workspace, $bundle, $like !== null && $like['version'] !== null);
        if ($why !== null) {
            return ['state' => self::BLOCKED, 'why' => $why, 'deleted' => $deleted] + $out;
        }
        if ($like !== null) {
            $piece = ['id' => $like['piece'], 'name' => $like['name']];
            if ($like['version'] !== null && ! $like['factory']) {
                return ['state' => self::LOOKALIKE, 'maybe' => $piece, 'version' => $like['version']] + $out;
            }
            if ($bundle['kind'] === 'agent') {
                // Cada negocio tiene un agente: el que nadie ha tocado recibe este, y al que armaron por su lado se le suma.
                return $like['factory'] ? $out : ['state' => self::CHANGED, 'changed' => true, 'own' => true, 'piece' => 'agent'] + $out;
            }

            return ['maybe' => $piece, 'deleted' => $deleted] + $out;
        }

        return ['state' => $unread ? self::CHECKING : self::MISSING, 'deleted' => $deleted] + $out;
    }

    /**
     * Un grupo se usa en otras cosas: publicarlo les cambia a quién le llegan, y hay que verlo antes de hacerlo en varios de una vez.
     *
     * @param  array<string, list<Unit>>  $out
     * @return array<string, list<Unit>>
     */
    private static function inUse(array $out): array
    {
        $ids = [];
        foreach ($out as $units) {
            foreach ($units as $u) {
                if ($u['kind'] === 'segment' && $u['piece'] !== null && in_array($u['state'], [self::UPDATE, self::CHANGED, self::DRAFT], true)) {
                    $ids[$u['piece']] = PrefixedId::decode(Segment::ID_PREFIX, $u['piece']);
                }
            }
        }
        $counts = SegmentUsage::counts(array_values(array_filter($ids, 'is_string')));

        return array_map(fn (array $units): array => array_map(fn (array $u): array => isset($counts[$ids[$u['piece']] ?? '']) ? ['uses' => RolloutWorker::counted($counts[$ids[$u['piece']]])] + $u : $u, $units), $out);
    }

    /**
     * Un cliente con sus piezas. A quien ya tiene el kit, una pieza nueva le falta: también es algo por llevar. La que borró, o la que se parece a
     * otra que ya tiene, no: esa la decide una persona.
     *
     * @param  list<Unit>  $units
     * @return array<string, mixed>
     */
    private static function client(Workspace $workspace, AgencyTemplate $template, array $units): array
    {
        $has = array_any($units, fn (array $u): bool => ! in_array($u['state'], [self::MISSING, self::BLOCKED, self::LOOKALIKE, self::CHECKING], true) && ! $u['own']);
        $states = array_map(fn (array $u): string => $u['state'] === self::MISSING && $has ? ($u['deleted'] || $u['maybe'] !== null ? self::CURRENT : self::UPDATE) : $u['state'], $units);

        return [
            'id' => $workspace->publicId(),
            'name' => $workspace->name,
            'state' => array_find(self::FIRST, fn (string $s): bool => in_array($s, $states, true)) ?? self::MISSING,
            'has' => $has,
            'origin' => $template->source_workspace_id === $workspace->id,
            'units' => $units,
        ];
    }

    /**
     * Qué cambia, una sola vez, según la versión que tienen: casi todos tienen la misma; los que se quedaron en una más vieja, aparte.
     *
     * @param  array<string, array<string, mixed>>  $units
     * @param  Collection<int, AgencyInstall>  $installs
     * @param  list<array<string, mixed>>  $clients
     * @return list<array{from: int, clients: int, summary: list<string>, rows: list<array<string, mixed>>}>
     */
    private function changes(AgencyTemplate $template, AgencyTemplateVersion $version, array $units, Collection $installs, array $clients): array
    {
        $pending = array_column(array_filter($clients, fn (array $c): bool => in_array($c['state'], [self::UPDATE, self::CHANGED, self::CHECKING], true)), 'id');
        $from = [];
        foreach ($installs->where('version', '<', $version->number)->whereNull('detached_at')->groupBy('workspace_id') as $id => $list) {
            if (in_array(Workspace::ID_PREFIX.'_'.$id, $pending, true)) {
                $from[(int) $list->min('version')][] = $id;
            }
        }
        if ($from === [] && $version->number > 1) {
            $from[$version->number - 1] = []; // aunque ya la tengan todos, se ve qué trajo la última
        }
        uasort($from, fn (array $a, array $b): int => count($b) <=> count($a));
        $out = [];
        foreach (array_slice($from, 0, 4, true) as $number => $list) {
            $old = $this->installs->version($template->id, $number);
            $rows = $old === null ? [] : TemplateUnits::rows(TemplateUnits::of($old->payload), $units);
            $out[] = ['from' => $number, 'clients' => count($list), 'summary' => TemplateUnits::summary($rows, 8), 'rows' => $rows];
        }

        return $out;
    }
}
