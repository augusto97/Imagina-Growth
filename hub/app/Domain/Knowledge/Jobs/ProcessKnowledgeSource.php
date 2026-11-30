<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Jobs;

use App\Domain\Knowledge\Actions\IndexKnowledgeSource;
use App\Domain\Knowledge\Contracts\TextEmbedder;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Lee y parte una fuente de la biblioteca fuera de la petición (cola `default`). Único por fuente mientras espera:
 * guardar dos veces seguidas no la lee dos veces. Si falla tres veces por algo inesperado, queda `failed`.
 */
final class ProcessKnowledgeSource implements ShouldBeUnique, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 180;

    public int $uniqueFor = 600;

    public function __construct(public string $workspaceIdValue, public string $sourceId)
    {
        $this->onQueue('default');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    public function uniqueId(): string
    {
        return $this->sourceId;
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

    public function handle(IndexKnowledgeSource $index): void
    {
        $source = KnowledgeSource::query()->where('workspace_id', $this->workspaceIdValue)->find($this->sourceId);
        if ($source !== null) {
            $index->handle($source);
            // Los vectores de los trozos nuevos (búsqueda por significado, 0.7.0), aparte: si el servicio de ML no
            // responde, la fuente queda lista igual y se busca por palabras hasta que lleguen.
            if (app(TextEmbedder::class)->enabled() && $source->fresh()?->status === KnowledgeSource::STATUS_READY) {
                EmbedKnowledgeSourceChunks::dispatch($this->workspaceIdValue);
            }
        }
    }

    public function failed(?Throwable $e): void
    {
        KnowledgeSource::withoutWorkspaceScope()->where('workspace_id', $this->workspaceIdValue)->whereKey($this->sourceId)
            ->where('status', KnowledgeSource::STATUS_PROCESSING)->update(['status' => KnowledgeSource::STATUS_FAILED, 'error' => 'unreadable']);
    }
}
