<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout;

use App\Domain\Agency\Models\AgencyTemplate;
use App\Domain\Agency\Models\AgencyTemplateVersion;
use App\Domain\Agency\Rollout\Pieces\Piece;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Las copias que ya estaban antes de que la app llevara la cuenta (0.94.0, docs/diseno/para-la-agencia.md §7): en los clientes sin unir, la pieza
 * que se llama igual (o salió de la misma de la biblioteca) y si es igual a alguna versión de la plantilla. Aquí nada se une solo: se propone.
 *
 * @phpstan-type Found array{piece: string, name: string, version: int|null, factory: bool}
 */
final class Lookalikes
{
    private const TABLES = ['flow' => 'flows', 'segment' => 'segments', 'widget' => 'onsite_widgets', 'template' => 'templates', 'campaign' => 'campaigns'];

    /** Cuántas se miran por cliente. */
    private const EACH = 4;

    /** Un rato: la pantalla vuelve a preguntar mientras se comparan, y al unir se compara otra vez. */
    private const MINUTES = 10;

    public function __construct(private readonly Installs $installs) {}

    /**
     * @param  Collection<int, AgencyTemplateVersion>  $versions  las de la plantilla, de la más nueva a la más vieja
     * @param  array<string, mixed>  $bundle  la pieza en la versión nueva
     * @param  Collection<int|string, Workspace>  $workspaces  los que no la tienen unida
     * @return array<string, Found|null> negocio => la que se parece; null si aún no se ha comparado. Sin el negocio, no hay ninguna
     */
    public function find(AgencyTemplate $template, Collection $versions, string $unit, array $bundle, Collection $workspaces, float $until): array
    {
        $kind = (string) $bundle['kind'];
        $prints = [];
        foreach ($versions as $version) {
            if (isset($version->parts[$unit])) {
                $prints[$version->number] = PieceParts::print($version->parts[$unit]);
            }
        }
        $out = [];
        foreach ($this->candidates($template, $kind, $bundle, $workspaces) as $workspaceId => $pieces) {
            $workspace = $workspaces->first(fn (Workspace $w): bool => (string) $w->id === $workspaceId);
            $best = null;
            foreach ($pieces as [$id, $name, $stamp]) {
                $key = 'agency:lookalike:'.sha1($template->id.'|'.$template->version.'|'.$unit.'|'.$workspaceId.'|'.$id.'|'.$stamp);
                /** @var array{version: int|null, factory: bool}|array{}|null $found */
                $found = Cache::get($key);
                if ($found === null) {
                    if (microtime(true) > $until) {
                        $out[$workspaceId] = null;

                        continue 2;
                    }
                    $found = $workspace === null ? [] : $this->compare($workspace, $kind, $id, $prints);
                    Cache::put($key, $found, now()->addMinutes(self::MINUTES));
                }
                if ($found === []) {
                    continue; // la borraron entre tanto
                }
                $found = ['piece' => $id, 'name' => $name] + $found;
                if ($best === null || ($best['version'] ?? 0) < ($found['version'] ?? 0)) {
                    $best = $found;
                }
            }
            if ($best !== null) {
                $out[$workspaceId] = $best;
            }
        }

        return $out;
    }

    /**
     * ¿A cuál versión es igual?
     *
     * @param  array<int, string>  $prints
     * @return array{version: int|null, factory: bool}|array{}
     */
    public function compare(Workspace $workspace, string $kind, string $pieceId, array $prints): array
    {
        $trace = $this->installs->read($workspace, $kind, $pieceId);
        if ($trace === null) {
            return [];
        }
        $hashes = PieceParts::hashes($trace['bundle']);
        $print = PieceParts::print($hashes);
        krsort($prints);

        return ['version' => array_find_key($prints, fn (string $p): bool => $p === $print), 'factory' => $kind === 'agent' && $hashes === PieceParts::hashes(PieceBundle::factoryAgent())];
    }

    /**
     * @param  array<string, mixed>  $bundle
     * @param  Collection<int|string, Workspace>  $workspaces
     * @return array<string, list<array{0: string, 1: string, 2: string}>> negocio => [pieza, nombre, sello]
     */
    private function candidates(AgencyTemplate $template, string $kind, array $bundle, Collection $workspaces): array
    {
        $ids = array_values($workspaces->map(fn (Workspace $w): string => (string) $w->id)->all());
        if ($ids === []) {
            return [];
        }
        if ($kind === 'agent') {
            $stamps = PieceStamps::agents($ids);

            return array_combine($ids, array_map(fn (string $id): array => [['agent', '', $stamps[$id] ?? 'blank']], $ids));
        }
        $item = (array) ($bundle['item'] ?? []);
        $names = array_values(array_unique(array_filter([trim($template->name), trim((string) ($bundle['name'] ?? '')), trim((string) ($item['name'] ?? ''))], fn (string $n): bool => $n !== '')));
        $query = DB::table(self::TABLES[$kind])->whereIn('workspace_id', $ids);
        match ($kind) {
            'flow' => $query->where('status', '!=', 'archived')->where(fn ($q) => $q->whereIn('name', $names)
                ->when(is_string($item['template_key'] ?? null) && $item['template_key'] !== '', fn ($q) => $q->orWhere('template_key', $item['template_key']))),
            'segment' => $query->whereNull('deleted_at')->where('kind', 'dynamic')->where('is_system', false)->whereIn('name', $names),
            'widget' => $query->where('status', '!=', 'archived')->where('kind', $item['kind'] ?? null)->whereIn('name', $names),
            'template' => $query->where('status', '!=', 'archived')->whereNull('campaign_id')->where('channel', $item['channel'] ?? null)->whereIn('name', $names),
            default => $query->where('status', 'draft')->where('channel', $item['channel'] ?? null)->whereIn('name', $names),
        };
        $out = [];
        foreach ($query->orderByDesc('updated_at')->limit(count($ids) * self::EACH)->get(['id', 'workspace_id', 'name', 'updated_at']) as $row) {
            if (count($out[$row->workspace_id] ?? []) < self::EACH) {
                $out[(string) $row->workspace_id][] = [Piece::PREFIXES[$kind].'_'.$row->id, (string) $row->name, (string) $row->updated_at];
            }
        }

        return $out;
    }
}
