<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Jobs;

use App\Domain\Intelligence\Ai\Agent\Actions\ReportPageChange;
use App\Domain\Intelligence\Ai\Agent\Actions\ReviewAgentKnowledge;
use App\Domain\Intelligence\Ai\Agent\Support\KnowledgeInventory;
use App\Domain\Knowledge\Actions\IndexKnowledgeSource;
use App\Domain\Knowledge\Contracts\TextEmbedder;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Lee y parte una fuente de la biblioteca fuera de la petición (cola `default`). Único por fuente mientras espera:
 * guardar dos veces seguidas no la lee dos veces. Si la cambian cuando ya se está leyendo, el cambio encola su propia lectura
 * (0.84.0) y la que corría se descarta (`IndexKnowledgeSource`). Si falla tres veces por algo inesperado, queda `failed`.
 */
final class ProcessKnowledgeSource implements ShouldBeUniqueUntilProcessing, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 180;

    public int $uniqueFor = 600;

    /** La relee el programador (0.78.0), no una persona: avisa si cambió un precio o una política. */
    public bool $again = false;

    public function __construct(public string $workspaceIdValue, public string $sourceId)
    {
        $this->onQueue('default');
    }

    public static function again(string $workspaceId, string $sourceId): self
    {
        $job = new self($workspaceId, $sourceId);
        $job->again = true;

        return $job;
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    public function uniqueId(): string
    {
        // Una relectura programada no le quita el turno a «Volver a leer».
        return $this->sourceId.($this->again ? ':again' : '');
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(IndexKnowledgeSource $index, ReportPageChange $report): void
    {
        $source = KnowledgeSource::query()->where('workspace_id', $this->workspaceIdValue)->find($this->sourceId);
        if ($source !== null) {
            $this->again ? $this->readAgain($source, $index, $report) : $index->handle($source);
            // Los vectores de los trozos nuevos (búsqueda por significado, 0.7.0), aparte: si el servicio de ML no
            // responde, la fuente queda lista igual y se busca por palabras hasta que lleguen.
            if (app(TextEmbedder::class)->enabled() && $source->fresh()?->status === KnowledgeSource::STATUS_READY) {
                EmbedKnowledgeSourceChunks::dispatch($this->workspaceIdValue);
            }
        }
    }

    private function readAgain(KnowledgeSource $source, IndexKnowledgeSource $index, ReportPageChange $report): void
    {
        $workspace = Workspace::query()->findOrFail($source->workspace_id);
        $before = KnowledgeInventory::fingerprint($workspace);
        $changes = $index->handle($source, true);
        // «Ordena lo que sabe» usa IA y corre cuando algo cambia: que una página cambie sola no gasta en eso.
        if (Cache::get(ReviewAgentKnowledge::fingerprintKey($workspace->id)) === $before) {
            Cache::forever(ReviewAgentKnowledge::fingerprintKey($workspace->id), KnowledgeInventory::fingerprint($workspace));
        }
        if ($changes !== []) {
            $report->handle($workspace, $source, $changes);
        }
    }

    public function failed(?Throwable $e): void
    {
        KnowledgeSource::withoutWorkspaceScope()->where('workspace_id', $this->workspaceIdValue)->whereKey($this->sourceId)
            ->where('status', KnowledgeSource::STATUS_PROCESSING)->update(['status' => KnowledgeSource::STATUS_FAILED, 'error' => 'unreadable']);
    }
}
