<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import\Jobs;

use App\Domain\Segments\Actions\ComputeSegmentsQuietly;
use App\Domain\Services\Leads\Import\BringRows;
use App\Domain\Services\Leads\Import\BringStages;
use App\Domain\Services\Leads\Import\BroughtNote;
use App\Domain\Services\Leads\Import\DealRow;
use App\Domain\Services\Leads\Import\Files\StoredRows;
use App\Domain\Services\Leads\Import\IssueFile;
use App\Domain\Services\Leads\Import\Planner;
use App\Domain\Services\Leads\Import\Proposal;
use App\Domain\Services\Leads\Import\SheetFacts;
use App\Domain\Services\Leads\Import\Tally;
use App\Domain\Services\Leads\Models\LeadImport;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Trae el embudo de otro programa (0.92.0, «Traer mi embudo»): crea las etapas que se eligieron y guarda las ventas por lotes, en
 * silencio (`BringRows`).
 *
 * **Se puede cortar y sigue:** cada lote guarda en la misma transacción sus filas y hasta dónde iba, así al volver no repite ni salta
 * ninguna. Pasado `$budget` sigue en otro trabajo. Si algo lo detiene queda `failed` con el archivo guardado, y «Seguir» continúa.
 */
final class BringLeads implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 1800;

    public int $tries = 3;

    public int $maxExceptions = 1;

    /** Filas seguidas que fallan al guardarse antes de detenerse: ya no es la fila, es la base de datos. */
    private const MAX_FAILURES = 20;

    private int $failures = 0;

    /** @param  int  $budget  segundos que trabaja antes de seguir en otro trabajo */
    public function __construct(public string $workspaceIdValue, public string $importId, public int $budget = 1200)
    {
        $this->onQueue('analytics'); // trabajo largo: lo atiende la conexión redis-long (hub/CLAUDE.md §15)
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(CurrentWorkspace $current, BringStages $stages, ComputeSegmentsQuietly $segments, RecordAuditLog $audit): void
    {
        $import = LeadImport::query()->findOrFail($this->importId);
        $sheet = SheetFacts::from($import->facts['deals'] ?? null);
        if (! in_array($import->status, ['queued', 'running'], true) || $sheet === null) {
            return;
        }
        $workspace = $current->get();
        $started = microtime(true);
        try {
            $this->start($import, $workspace, $stages);
            $planner = Planner::for($import, $workspace, Proposal::pipelines($workspace), CarbonImmutable::instance($import->started_at ?? now()))->survey();
            foreach ($planner->batches($import->cursor) as $cursor => $rows) {
                if (! $this->batch($planner, $import, $workspace, $sheet, $cursor, $rows)) {
                    return; // otro proceso ya va más adelante
                }
                if (microtime(true) - $started >= $this->budget) {
                    self::dispatch($this->workspaceIdValue, $this->importId, $this->budget);

                    return;
                }
            }
            $import->status = 'completed';
        } catch (Throwable $e) {
            self::log($import, $e);
            $import->refresh();
            if ($import->started_at === null) {
                $this->failed($e);

                return;
            }
            $import->status = 'failed';
        }
        $this->finish($import, $workspace, $segments, $audit);
    }

    /**
     * Se acabó el tiempo o la memoria a mitad de un lote: lo que entró se queda y «Seguir» continúa desde ahí. Si no alcanzó a empezar,
     * vuelve a quedar lista para traer, con lo que ya se había decidido.
     */
    public function failed(?Throwable $e = null): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        $import = LeadImport::query()->withoutGlobalScopes()->where('workspace_id', $this->workspaceIdValue)->whereKey($this->importId)->whereIn('status', ['queued', 'running'])->first();
        if ($workspace === null || $import === null) {
            return;
        }
        if ($import->started_at === null) {
            $import->forceFill(['status' => 'ready', 'errors' => [['row' => '', 'kind' => 'start', 'message' => (string) __('No alcanzó a empezar y no entró nada. Inténtalo otra vez.')]]])->save();

            return;
        }
        $import->forceFill(['status' => 'failed', 'finished_at' => now(), 'settled_at' => now()])->save();
        app(ComputeSegmentsQuietly::class)->all($workspace);
    }

    /** La hora de llegada y las etapas nuevas, una sola vez. */
    private function start(LeadImport $import, Workspace $workspace, BringStages $stages): void
    {
        DB::transaction(function () use ($import, $workspace, $stages): void {
            if ($import->started_at === null) {
                IssueFile::forget($import); // las de la revisión: ahora cuentan las de verdad
                $import->forceFill(['started_at' => now()->startOfSecond(), 'totals' => Tally::ZERO, 'errors' => [], 'preview' => null]);
                $stages->handle($import, $workspace);
            }
            $import->forceFill(['status' => 'running', 'finished_at' => null, 'settled_at' => null])->save();
        });
    }

    /**
     * Un lote. Si alguien más creó a la misma persona en ese instante (escribió por WhatsApp mientras entraba el archivo), se repite: la
     * segunda vez ya la encuentra. Si vuelve a fallar, fila por fila, para que una sola no deje por fuera a las otras.
     *
     * @param  non-empty-list<DealRow>  $rows
     */
    private function batch(Planner $planner, LeadImport $import, Workspace $workspace, SheetFacts $sheet, int $cursor, array $rows): bool
    {
        foreach ([1, 2] as $_) {
            try {
                return $this->save($planner, $import, $workspace, $sheet, $cursor, $rows);
            } catch (QueryException $e) {
                self::log($import, $e);
                $import->refresh();
            }
        }
        $base = $cursor - $rows[count($rows) - 1]->line;
        foreach ($rows as $row) {
            try {
                $ok = $this->save($planner, $import, $workspace, $sheet, $base + $row->line, [$row]);
                $this->failures = 0;
            } catch (QueryException $e) {
                self::log($import, $e, $row->line);
                if (++$this->failures >= self::MAX_FAILURES) {
                    throw $e;
                }
                $import->refresh();
                $ok = $this->save($planner, $import, $workspace, $sheet, $base + $row->line, [$row], unsaved: true);
            }
            if (! $ok) {
                return false;
            }
        }

        return true;
    }

    /**
     * Guarda las filas y hasta dónde iba, todo o nada.
     *
     * @param  non-empty-list<DealRow>  $rows
     * @param  bool  $unsaved  no se pudieron guardar: solo se cuentan
     */
    private function save(Planner $planner, LeadImport $import, Workspace $workspace, SheetFacts $sheet, int $cursor, array $rows, bool $unsaved = false): bool
    {
        return DB::transaction(function () use ($planner, $import, $workspace, $sheet, $cursor, $rows, $unsaved): bool {
            $now = LeadImport::query()->whereKey($import->id)->lockForUpdate()->first(['id', 'workspace_id', 'status', 'cursor']);
            if ($now === null || $now->status !== 'running' || $now->cursor !== $import->cursor) {
                return false;
            }
            // Las etapas como están en este momento, y quietas hasta que el lote entre: nadie quita una con sus ventas a medio llegar.
            $planner->stages = $planner->stages->on([], LeadPipeline::query()->orderByDesc('is_default')->orderBy('created_at')->orderBy('id')->sharedLock()->get());
            $here = $planner->here($rows);
            $bring = new BringRows($workspace, $import, $planner);
            $tally = new Tally($sheet, $import->totals ?? Tally::ZERO, $import->errors ?? []);
            $issues = [];
            foreach ($rows as $row) {
                $step = $planner->decide($row, $here);
                if ($unsaved) {
                    $step->unsaved();
                }
                $bring->bring($step, $here);
                $message = $tally->add($step);
                if ($message !== null) {
                    $issues[] = IssueFile::row($step, $sheet, $message);
                }
            }
            $bring->flush();
            IssueFile::add($import, $issues);
            $import->forceFill(['totals' => $tally->totals, 'errors' => $tally->issues, 'cursor' => $cursor])->save();

            return true;
        });
    }

    private function finish(LeadImport $import, Workspace $workspace, ComputeSegmentsQuietly $segments, RecordAuditLog $audit): void
    {
        $rows = fn () => DB::table('lead_import_rows')->where('workspace_id', $workspace->id)->where('lead_import_id', $import->id);
        $new = $rows()->where('new_contact', true)->count();
        $totals = ['new_people' => $new, 'known_people' => $rows()->distinct()->count('contact_id') - $new] + ($import->totals ?? Tally::ZERO);
        $import->forceFill(['totals' => $totals, 'finished_at' => now()])->save();
        if ($import->status === 'completed') {
            StoredRows::forget($import);
        }
        Cache::put(RedisKey::for($workspace->id, 'leads:any'), true, 300);
        $audit->handle('leads.imported', $import, ['imported_from' => BroughtNote::program($import->source), 'deals_in' => $totals['open'] + $totals['won'] + $totals['lost'], 'people_in' => $new]
            + ($import->status === 'failed' ? ['unfinished' => true] : []), $workspace->id, null, $import->user_id);
        // Los grupos con estas personas adentro, ya y sin avisar; mientras tanto `JustBrought` las deja por fuera de los avisos.
        if ($segments->now($workspace)['failed'] > 0) {
            $segments->all($workspace);
        }
        $import->forceFill(['settled_at' => now()])->save();
    }

    /** Solo la clase y el código: el mensaje de la base de datos trae los datos de la fila. */
    private static function log(LeadImport $import, Throwable $e, int $line = 0): void
    {
        Log::warning('leads.import_failed', ['import' => $import->publicId(), 'row' => $line, 'error' => $e::class, 'code' => (string) $e->getCode()]);
    }
}
