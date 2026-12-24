<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout;

use App\Domain\Agency\Models\AgencyInstall;
use App\Domain\Agency\Models\AgencyTemplate;
use App\Domain\Agency\Models\AgencyTemplateVersion;
use App\Domain\Agency\Rollout\Pieces\Piece;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Cache;

/**
 * Unir a la plantilla las copias que ya estaban antes de que la app llevara la cuenta (0.94.0, docs/diseno/para-la-agencia.md §7): «Estas 5 son iguales
 * a la plantilla. ¿Las unimos?». Se vuelve a comparar en ese momento. Una que alguien une aunque sea distinta queda en la versión a la que más se
 * parece, y lo distinto cuenta como de ese cliente: nunca se pierde sin que alguien lo decida.
 */
final class RolloutJoin
{
    private const SECONDS = 8.0;

    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly TemplateVersions $versions,
        private readonly Installs $installs,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @param  list<array{workspace: Workspace, unit: string, piece: string}>  $picks
     * @return array{joined: int, left: list<array{id: string, unit: string, piece: string}>, failed: list<array{id: string, name: string, error: string}>}
     */
    public function handle(AgencyTemplate $template, array $picks, User $user): array
    {
        $current = $this->versions->current($template);
        $units = TemplateUnits::of($current->payload);
        $versions = AgencyTemplateVersion::query()->where('template_id', $template->id)->orderByDesc('number')->get(['id', 'template_id', 'account_id', 'number', 'parts']);
        $until = microtime(true) + self::SECONDS;
        $out = ['joined' => 0, 'left' => [], 'failed' => []];
        foreach ($picks as $pick) {
            ['workspace' => $workspace, 'unit' => $unit, 'piece' => $pieceId] = $pick;
            if (microtime(true) > $until) {
                $out['left'][] = ['id' => $workspace->publicId(), 'unit' => $unit, 'piece' => $pieceId]; // la pantalla las vuelve a pedir

                continue;
            }
            $kind = (string) ($units[$unit]['kind'] ?? '');
            $why = match (true) {
                $kind === '' => 'template_gone',
                $kind !== 'agent' && ! str_starts_with($pieceId, Piece::PREFIXES[$kind].'_') => 'other_kind',
                default => null,
            };
            $trace = $why === null ? $this->installs->read($workspace, $kind, $kind === 'agent' ? 'agent' : $pieceId) : null;
            if ($trace === null) {
                $out['failed'][] = ['id' => $workspace->publicId(), 'name' => $workspace->name, 'error' => (string) __('agency_rollout.errors.'.($why ?? 'piece_gone'))];

                continue;
            }
            $now = PieceParts::hashes($trace['bundle']);
            $best = null;
            $least = PHP_INT_MAX;
            foreach ($versions as $version) {
                if (! isset($version->parts[$unit])) {
                    continue;
                }
                [$was, $is] = PieceParts::align($version->parts[$unit], $now);
                $count = count(PieceMerge::changed($was, $is));
                if ($count < $least) {
                    [$best, $least] = [$version, $count];
                }
            }
            if ($best === null) {
                continue;
            }
            // Otra persona pudo unirla o llevarle la nueva entre tanto: esa manda.
            Cache::lock('agency:rollout:client:'.$workspace->id, 30)->get(function () use ($template, $best, $workspace, $unit, $kind, $pieceId, &$out): void {
                $has = AgencyInstall::query()->where('template_id', $template->id)->where('workspace_id', $workspace->id)->where('unit', $unit)->first();
                if ($has === null || $this->current->run($workspace, fn (): bool => $has->piece_id === null || Piece::of($kind)->find($has->piece_id) === null)) {
                    $this->installs->record($best, $workspace, $unit, $kind, $kind === 'agent' ? 'agent' : $pieceId, source: true);
                }
                $out['joined']++;
            });
        }
        if ($out['joined'] > 0) {
            $this->audit->handle('agency.installs_joined', $template, ['name' => $template->name, 'clients' => $out['joined']], null, $template->account_id, $user->id);
        }

        return $out;
    }
}
