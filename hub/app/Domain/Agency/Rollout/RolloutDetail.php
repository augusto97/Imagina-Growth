<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout;

use App\Domain\Agency\Models\AgencyInstall;
use App\Domain\Agency\Models\AgencyRolloutClient as Row;
use App\Domain\Agency\Models\AgencyTemplate;
use App\Domain\Agency\Portable\OwnData;
use App\Domain\Agency\Portable\OwnValues;
use App\Domain\Agency\Rollout\Pieces\Piece;
use App\Domain\Segments\Compiler\SegmentTimeout;
use App\Domain\Segments\Models\Segment;
use App\Domain\Segments\Queries\SegmentPreview;
use App\Domain\Segments\Queries\SegmentUsage;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;

/**
 * Un cliente mirado de cerca antes de llevarle la mejora (0.94.0, docs/diseno/para-la-agencia.md §2): qué cambió él, qué trae la nueva, qué
 * cambiaron los dos y cómo quedaría de cada forma. Para saberlo de verdad se pone y se quita dentro de una transacción
 * ({@see RolloutWorker::rehearse}): no queda nada.
 *
 * Los textos salen con lo de ese negocio (su nombre, su teléfono), no con las marcas del paquete.
 *
 * @phpstan-import-type Row from PieceWords as WordsRow
 */
final class RolloutDetail
{
    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly TemplateVersions $versions,
        private readonly Installs $installs,
        private readonly RolloutWorker $worker,
        private readonly SegmentPreview $people,
    ) {}

    /** @return array<string, mixed>|null null si la plantilla no tiene esa pieza */
    public function of(AgencyTemplate $template, string $unit, Workspace $workspace, User $user): ?array
    {
        $version = $this->versions->current($template);
        $new = TemplateUnits::of($version->payload)[$unit] ?? null;
        if ($new === null) {
            return null;
        }
        $kind = (string) $new['kind'];
        $install = AgencyInstall::query()->ofAccount($template->account_id)->where('template_id', $template->id)->where('workspace_id', $workspace->id)->where('unit', $unit)->first();
        $own = $this->current->run($workspace, fn (): OwnData => OwnData::of($workspace));
        $out = ['client' => ['id' => $workspace->publicId(), 'name' => $workspace->name], 'unit' => $unit, 'kind' => $kind, 'version' => $install?->version, 'latest' => $version->number,
            'piece' => null, 'mine' => [], 'brings' => [], 'kept' => [], 'merge' => null, 'replace' => null, 'uses' => null, 'people' => null];
        $row = fn (string $action): Row => new Row(['workspace_id' => $workspace->id, 'unit' => $unit, 'kind' => $kind, 'action' => $action]);
        $merge = $install === null && $kind !== 'agent' ? null : $this->worker->rehearse($row(Row::MERGE), $version, $new, $install, $workspace, $user);
        if ($merge === null) {
            // No la tiene: llega completa.
            return ['brings' => self::fill($own, PieceWords::rows(PieceBundle::blank($kind), $new))] + $out;
        }
        $landing = $merge['landing'];
        $out['piece'] = $this->current->run($workspace, fn (): ?array => ($model = Piece::of($kind)->find($install->piece_id ?? 'agent')) === null ? null
            : ['id' => $install->piece_id ?? 'agent', 'name' => Piece::of($kind)->name($model)]);
        $out['mine'] = self::fill($own, $landing->mine($merge['plan']));
        $out['brings'] = self::fill($own, $landing->brings());
        $out['kept'] = self::fill($own, $landing->kept($merge['plan']));
        $side = fn (array $r): array => ['ok' => $r['ok'], 'why' => $r['why'], 'notes' => $r['notes'], 'changes' => self::fill($own, $r['landing']->changes($r['plan']))];
        $out['merge'] = $side($merge);
        // Sin nada suyo, sumar y poner la nueva es lo mismo.
        $replace = $merge['plan']['mine'] === [] ? null : $this->worker->rehearse($row(Row::REPLACE), $version, $new, $install, $workspace, $user);
        $out['replace'] = $replace === null ? null : $side($replace);
        if ($kind === 'segment') {
            $out = $this->group($workspace, (string) $install?->piece_id, ['merge' => $merge, 'replace' => $replace]) + $out;
        } elseif ($kind === 'template') {
            $out['uses'] = $this->current->run($workspace, fn (): ?string => ($model = Piece::of($kind)->find((string) $install?->piece_id)) !== null && Piece::of($kind)->held($workspace, $model) ? (string) __('agency_rollout.uses.somewhere') : null);
        }

        return $out;
    }

    /**
     * Un grupo se usa en otras cosas: cuáles, y de cuántas personas pasa a tener.
     *
     * @param  array{merge: array<string, mixed>, replace: array<string, mixed>|null}  $sides
     * @return array{uses: string|null, used_in: list<array{kind: string, name: string}>, people: array{now: int, merge: int|null, replace: int|null}|null}
     */
    private function group(Workspace $workspace, string $pieceId, array $sides): array
    {
        return $this->current->run($workspace, function () use ($workspace, $pieceId, $sides): array {
            $segment = Segment::findByPublicId($pieceId);
            if ($segment === null) {
                return ['uses' => null, 'used_in' => [], 'people' => null];
            }
            $used = SegmentUsage::of($segment);
            $count = function (?array $side) use ($workspace): ?int {
                if ($side === null || $side['plan']['take'] === []) {
                    return null;
                }
                try {
                    $landing = $side['landing'];
                    $arrival = (new Graft(OwnData::of($workspace), fn (string $key): ?string => isset($landing->trace['ids'][$key]) ? Segment::ID_PREFIX.'_'.$landing->trace['ids'][$key] : null))
                        ->onto($landing->merged($side['plan'])['item']['definition'] ?? null, $landing->trace['raw']['definition'] ?? null, $landing->trace['bundle']['item']['definition'] ?? null);

                    return is_array($arrival) ? (int) $this->people->handle($workspace, $arrival, false, 0)['count'] : null;
                } catch (SegmentTimeout|\InvalidArgumentException|\RuntimeException) {
                    return null; // usa algo que aún no está en ese negocio: se sabrá al publicarla
                }
            };

            return [
                'uses' => $used === [] ? null : RolloutWorker::uses($segment),
                'used_in' => array_map(fn (array $u): array => ['kind' => $u['kind'], 'name' => $u['name']], array_slice($used, 0, 20)),
                'people' => ['now' => (int) $segment->member_count, 'merge' => $count($sides['merge']), 'replace' => $count($sides['replace'])],
            ];
        });
    }

    /**
     * Las frases y los textos con lo de ese negocio.
     *
     * @param  list<WordsRow>  $rows
     * @return list<WordsRow>
     */
    private static function fill(OwnData $own, array $rows): array
    {
        return array_map(fn (array $row): array => ['text' => $own->fill($row['text'], new OwnValues), 'before' => $own->fill($row['before'], new OwnValues), 'after' => $own->fill($row['after'], new OwnValues)] + $row, $rows);
    }
}
