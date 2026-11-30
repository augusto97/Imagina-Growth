<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Actions;

use App\Domain\Knowledge\Contracts\TextEmbedder;
use App\Domain\Knowledge\Models\KnowledgeChunk;
use App\Domain\Knowledge\Support\KnowledgeVectors;
use Illuminate\Database\Eloquent\Builder;

/**
 * Calcula los vectores de los trozos que no los tienen (o los tienen de otro modelo) de un espacio de trabajo (0.7.0).
 * Cada trozo se parte en ventanas que el modelo lee enteras y su vector es el promedio; se piden de a 64 textos. Si el
 * servicio no responde, se detiene sin error: el programador vuelve a intentar (`igr:knowledge:embed`) y mientras
 * tanto el agente busca por palabras.
 */
final class EmbedKnowledgeChunks
{
    private const TEXTS_PER_CALL = 64;

    public function __construct(private readonly TextEmbedder $embedder) {}

    /** @return int|null los trozos que quedaron con vector; null si el servicio no estaba disponible */
    public function handle(string $workspaceId, int $max = 400): ?int
    {
        if (! $this->embedder->enabled()) {
            return null;
        }
        $model = $this->embedder->model();
        $chunks = self::pending($workspaceId, $model)->orderBy('id')->limit($max)->get(['id', 'heading', 'text']);
        $done = 0;
        $batch = [];
        $texts = 0;
        $words = (int) config('igr-ai.knowledge.embed_window_words', 80);
        foreach ($chunks as $chunk) {
            $windows = KnowledgeVectors::windows($chunk->heading, (string) $chunk->text, $words);
            if ($windows === []) {
                continue;
            }
            if ($texts + count($windows) > self::TEXTS_PER_CALL && $batch !== []) {
                $saved = $this->flush($batch, $model);
                if ($saved === null) {
                    return $done > 0 ? $done : null;
                }
                [$done, $batch, $texts] = [$done + $saved, [], 0];
            }
            $batch[] = [(int) $chunk->id, $windows];
            $texts += count($windows);
        }
        if ($batch !== []) {
            $saved = $this->flush($batch, $model);
            if ($saved === null) {
                return $done > 0 ? $done : null;
            }
            $done += $saved;
        }

        return $done;
    }

    /** @return Builder<KnowledgeChunk> */
    public static function pending(string $workspaceId, string $model): Builder
    {
        return KnowledgeChunk::query()->where('workspace_id', $workspaceId)
            ->where(fn ($q) => $q->whereNull('embedding')->orWhere('embedding_model', '!=', $model)->orWhereNull('embedding_model'));
    }

    /** @param list<array{0: int, 1: list<string>}> $batch */
    private function flush(array $batch, string $model): ?int
    {
        $texts = [];
        foreach ($batch as [, $windows]) {
            array_push($texts, ...$windows);
        }
        $vectors = $this->embedder->embed($texts, 'passage');
        if ($vectors === null) {
            return null;
        }
        $offset = 0;
        foreach ($batch as [$id, $windows]) {
            $mean = KnowledgeVectors::mean(array_slice($vectors, $offset, count($windows)));
            $offset += count($windows);
            KnowledgeChunk::query()->whereKey($id)->update(['embedding' => KnowledgeVectors::pack($mean), 'embedding_model' => $model]);
        }

        return count($batch);
    }
}
