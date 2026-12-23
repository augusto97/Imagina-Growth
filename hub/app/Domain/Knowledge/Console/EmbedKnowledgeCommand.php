<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Console;

use App\Domain\Knowledge\Actions\EmbedKnowledgeChunks;
use App\Domain\Knowledge\Contracts\TextEmbedder;
use App\Domain\Knowledge\Models\KnowledgeChunk;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;

/**
 * Pone al día los vectores de la biblioteca (0.7.0): los trozos sin vector o de otro modelo, de todos los espacios de
 * trabajo (o de uno). El programador lo corre cada 10 minutos con la búsqueda por significado encendida; retoma lo que
 * quedó pendiente si el servicio de ML no respondía o el modelo todavía cargaba.
 */
final class EmbedKnowledgeCommand extends Command
{
    protected $signature = 'igr:knowledge:embed {--workspace= : ws_… o ULID del espacio de trabajo} {--max=2000 : trozos como mucho por espacio de trabajo}';

    protected $description = 'Calcula los vectores pendientes de la biblioteca del agente (búsqueda por significado)';

    public function handle(TextEmbedder $embedder, EmbedKnowledgeChunks $embed, CurrentWorkspace $current): int
    {
        if (! $embedder->enabled()) {
            $this->line('La búsqueda por significado está apagada o el servicio de ML no está configurado.');

            return self::SUCCESS;
        }
        $only = (string) $this->option('workspace');
        $ids = KnowledgeChunk::withoutWorkspaceScope()
            ->where(fn ($q) => $q->whereNull('embedding')->orWhere('embedding_model', '!=', $embedder->model())->orWhereNull('embedding_model'))
            ->distinct()->pluck('workspace_id')->all();
        $total = 0;
        foreach (Workspace::query()->whereIn('id', $ids)->get() as $workspace) {
            if ($only !== '' && $only !== $workspace->publicId() && $only !== $workspace->id) {
                continue;
            }
            $done = 0;
            KeepGoing::run('knowledge.embed', function () use ($current, $workspace, $embed, &$done): void {
                $done = $current->run($workspace, fn () => $embed->handle($workspace->id, max(1, (int) $this->option('max'))));
            }, ['workspace' => $workspace->id]);
            if ($done === null) {
                $this->warn('El servicio de ML no respondió (o el modelo todavía carga): se vuelve a intentar en la próxima corrida.');

                return self::SUCCESS;
            }
            $total += $done;
        }
        $this->info("Trozos con vector nuevo: {$total}.");

        return self::SUCCESS;
    }
}
