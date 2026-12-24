<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import\Jobs;

use App\Domain\Segments\Actions\ComputeSegmentsQuietly;
use App\Domain\Services\Leads\Import\BroughtNote;
use App\Domain\Services\Leads\Import\Files\StoredRows;
use App\Domain\Services\Leads\Import\UndoLeads;
use App\Domain\Services\Leads\Models\LeadImport;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Deshace un embudo traído, por tandas y en silencio (0.92.0, `UndoLeads`). Pasado `$budget` sigue en otro trabajo. Si algo lo detiene,
 * la importación queda `failed` con lo que llevaba y «Deshacer» sigue desde ahí.
 */
final class UndoImport implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 1800;

    public int $tries = 3;

    public int $maxExceptions = 1;

    /** @param  int  $budget  segundos que trabaja antes de seguir en otro trabajo */
    public function __construct(public string $workspaceIdValue, public string $importId, public ?string $userId = null, public int $budget = 1200)
    {
        $this->onQueue('analytics');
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

    public function handle(CurrentWorkspace $current, UndoLeads $undo, ComputeSegmentsQuietly $segments, RecordAuditLog $audit): void
    {
        $import = LeadImport::query()->findOrFail($this->importId);
        if ($import->status !== 'undoing') {
            return;
        }
        $workspace = $current->get();
        $started = microtime(true);
        try {
            while ($undo->step($import, $workspace)) {
                if (microtime(true) - $started >= $this->budget) {
                    self::dispatch($this->workspaceIdValue, $this->importId, $this->userId, $this->budget);

                    return;
                }
            }
        } catch (Throwable $e) {
            Log::warning('leads.import_undo_failed', ['import' => $import->publicId(), 'error' => $e::class, 'code' => (string) $e->getCode()]);
            $this->stop($workspace, $segments);

            return;
        }
        if (($import->undo['phase'] ?? null) !== 'done') {
            return; // otro proceso la terminó
        }
        StoredRows::forget($import, everything: true);
        $import->forceFill(['status' => 'undone', 'undone_at' => now(), 'issue_parts' => 0])->save();
        Cache::forget(RedisKey::for($workspace->id, 'leads:any'));
        $done = $import->undo ?? UndoLeads::START;
        $audit->handle('leads.import_undone', $import, ['imported_from' => BroughtNote::program($import->source), 'deals_removed' => $done['leads'], 'deals_kept' => $done['kept_leads'], 'people_removed' => $done['people'], 'people_kept' => $done['kept_people']],
            $workspace->id, null, $this->userId);
        if ($segments->now($workspace)['failed'] > 0) {
            $segments->all($workspace);
        }
        $import->forceFill(['settled_at' => now()])->save();
    }

    /** Se acabó el tiempo o la memoria a mitad de una tanda. */
    public function failed(?Throwable $e = null): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($workspace !== null) {
            $this->stop($workspace, app(ComputeSegmentsQuietly::class));
        }
    }

    private function stop(Workspace $workspace, ComputeSegmentsQuietly $segments): void
    {
        $stopped = LeadImport::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->whereKey($this->importId)->where('status', 'undoing')->update(['status' => 'failed', 'settled_at' => now()]);
        if ($stopped > 0) {
            $segments->all($workspace);
        }
    }
}
