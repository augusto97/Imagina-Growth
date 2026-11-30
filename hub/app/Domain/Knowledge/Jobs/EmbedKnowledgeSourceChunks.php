<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Jobs;

use App\Domain\Knowledge\Actions\EmbedKnowledgeChunks;
use App\Domain\Knowledge\Contracts\TextEmbedder;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Los vectores de la biblioteca de un espacio de trabajo después de leer una fuente (0.7.0, cola `default`). Único por
 * espacio de trabajo: varias fuentes leídas seguidas se resuelven en una pasada. Si quedan más, se vuelve a encolar; si
 * el servicio no responde, lo retoma `igr:knowledge:embed`.
 */
final class EmbedKnowledgeSourceChunks implements ShouldBeUnique, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public int $uniqueFor = 600;

    public function __construct(public string $workspaceIdValue)
    {
        $this->onQueue('default');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    public function uniqueId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(EmbedKnowledgeChunks $embed, TextEmbedder $embedder): void
    {
        $done = $embed->handle($this->workspaceIdValue);
        if ($done !== null && $done > 0 && EmbedKnowledgeChunks::pending($this->workspaceIdValue, $embedder->model())->exists()) {
            self::dispatch($this->workspaceIdValue)->delay(now()->addSeconds(2));
        }
    }
}
