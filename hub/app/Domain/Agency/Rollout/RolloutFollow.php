<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout;

use App\Domain\Agency\Jobs\RolloutClientJob;
use App\Domain\Agency\Models\AgencyRollout;
use App\Domain\Agency\Models\AgencyRolloutClient as Row;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Qué pasó con una mejora después de llevarla (0.94.0): si el equipo del cliente la publicó, la descartó o borró la pieza desde su cuenta, y si
 * Meta ya respondió por un mensaje.
 */
final class RolloutFollow
{
    public function __construct(private readonly RolloutWorker $worker) {}

    /**
     * Pone al día las que siguen por publicar, hasta gastar unos segundos.
     *
     * @param  Collection<int, Row>  $rows
     */
    public function settle(Collection $rows, float $seconds = 1.0, bool $touch = false): void
    {
        $rows = $rows->filter(fn (Row $row): bool => $row->status === Row::DRAFT && $row->doing === null);
        if ($rows->isEmpty()) {
            return;
        }
        $until = microtime(true) + $seconds;
        $rollouts = AgencyRollout::query()->whereKey($rows->pluck('rollout_id')->unique()->all())->get()->keyBy('id');
        $workspaces = Workspace::query()->whereKey($rows->pluck('workspace_id')->unique()->all())->get()->keyBy('id');
        foreach ($rows as $row) {
            if (microtime(true) > $until) {
                return;
            }
            $rollout = $rollouts->get($row->rollout_id);
            $workspace = $workspaces->get($row->workspace_id);
            if ($rollout?->template_id === null || $workspace === null || (string) $workspace->account_id !== $rollout->account_id || WorkspaceClosure::isClosed($workspace)) {
                continue;
            }
            try {
                $this->worker->catchUp($row, $rollout->template_id, $workspace);
            } catch (Throwable $e) {
                Log::warning('igr.agency.rollout_follow_failed', ['rollout' => $rollout->id, 'workspace' => $workspace->id, 'error' => $e::class]);
            }
            if ($touch && $row->status === Row::DRAFT) {
                $row->touch();
            }
        }
    }

    /** Meta respondió por un mensaje de ese negocio: lo que esperaba se publica solo. Un rato después, cuando ya se cambió el mensaje. */
    public static function metaAnswered(WaTemplate $template): void
    {
        if (! $template->wasChanged('status')) {
            return;
        }
        foreach (Row::query()->where('workspace_id', $template->workspace_id)->where('status', Row::WAITING)->whereNull('doing')->get() as $row) {
            $row->forceFill(['doing' => Row::PUBLISH, 'attempts' => 0])->save();
            RolloutClientJob::dispatch($row->rollout_id, $row->workspace_id)->delay(now()->addSeconds(10))->afterCommit();
        }
    }
}
