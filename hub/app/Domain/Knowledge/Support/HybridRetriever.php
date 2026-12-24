<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Support;

use App\Domain\Knowledge\Contracts\KnowledgeRetriever;
use App\Domain\Knowledge\Contracts\TextEmbedder;
use App\Domain\Knowledge\Data\KnowledgeHit;
use App\Domain\Knowledge\Models\KnowledgeChunk;
use App\Domain\Knowledge\Models\KnowledgeSource;

/**
 * Búsqueda híbrida de la biblioteca (0.7.0, inteligencia.md §6.8): por palabras (`KeywordRetriever`) y por significado
 * (vectores del servicio de ML local), mezcladas con la fusión de rangos recíprocos (RRF: cada lista suma
 * 1 / (60 + puesto)). Un trozo que encuentran las dos sube primero; uno que solo encuentra el significado entra si su
 * coseno pasa de `semantic_min_score` y no está a más de `semantic_spread` del mejor («¿hacen domicilios?» encuentra
 * «Hacemos envíos a todo el país» aunque no comparten palabras).
 *
 * Sin la búsqueda por significado (apagada, sin el servicio, cargando o sin vectores todavía) es exactamente la búsqueda
 * por palabras. Los vectores se recorren en PHP: con el tope de la biblioteca (unos miles de trozos) son milisegundos.
 */
final class HybridRetriever implements KnowledgeRetriever
{
    private const RRF_K = 60;

    public function __construct(private readonly KeywordRetriever $keywords, private readonly TextEmbedder $embedder) {}

    public function search(string $workspaceId, string $query, int $limit = 4): array
    {
        $candidates = max($limit, (int) config('igr-ai.knowledge.semantic_candidates', 8));
        $keyword = $this->keywords->rank($workspaceId, $query, $candidates);
        if (! $this->embedder->enabled() || trim($query) === '') {
            return KeywordRetriever::cap(KnowledgeHits::safe($workspaceId, $keyword), $limit);
        }
        $nearest = $this->nearest($workspaceId, $query, $candidates);
        if ($nearest === null || $nearest === []) {
            return KeywordRetriever::cap(KnowledgeHits::safe($workspaceId, $keyword), $limit);
        }

        $scores = [];
        foreach (array_values($keyword) as $rank => $hit) {
            $scores[$hit->chunkId] = ($scores[$hit->chunkId] ?? 0.0) + 1 / (self::RRF_K + $rank + 1);
        }
        foreach (array_keys($nearest) as $rank => $chunkId) {
            $scores[$chunkId] = ($scores[$chunkId] ?? 0.0) + 1 / (self::RRF_K + $rank + 1);
        }
        arsort($scores);

        $byId = [];
        foreach ($keyword as $hit) {
            $byId[$hit->chunkId] = $hit;
        }
        $missing = array_values(array_diff(array_keys($scores), array_keys($byId)));
        foreach ($this->hits($workspaceId, $missing, $scores) as $hit) {
            $byId[$hit->chunkId] = $hit;
        }
        $ordered = [];
        foreach (array_keys($scores) as $chunkId) {
            if (isset($byId[$chunkId])) {
                $hit = $byId[$chunkId];
                $ordered[] = new KnowledgeHit($hit->chunkId, $hit->sourceId, $hit->sourceTitle, $hit->sourceKind, $hit->heading, $hit->text, round($scores[$chunkId] * 1000, 3));
            }
        }

        return KeywordRetriever::cap(KnowledgeHits::safe($workspaceId, $ordered), $limit);
    }

    /**
     * Los trozos más cercanos por significado (id → coseno), o null si no se pudo calcular el vector de la pregunta.
     *
     * @return array<int, float>|null
     */
    private function nearest(string $workspaceId, string $query, int $limit): ?array
    {
        $model = $this->embedder->model();
        $hasVectors = KnowledgeChunk::query()->where('workspace_id', $workspaceId)->where('embedding_model', $model)->whereNotNull('embedding')->exists();
        if (! $hasVectors) {
            return null;
        }
        $vector = $this->embedder->embed([mb_substr($query, 0, 500)], 'query')[0] ?? null;
        if ($vector === null || $vector === []) {
            return null;
        }
        $scores = [];
        foreach (KnowledgeChunk::query()->where('workspace_id', $workspaceId)->where('embedding_model', $model)->whereNotNull('embedding')
            ->select(['id', 'embedding'])->lazyById(500) as $row) {
            $scores[(int) $row->id] = KnowledgeVectors::dot($vector, KnowledgeVectors::unpack((string) $row->getAttribute('embedding')));
        }
        arsort($scores);
        $best = $scores === [] ? 0.0 : (float) reset($scores);
        $min = max((float) config('igr-ai.knowledge.semantic_min_score', 0.20), $best - (float) config('igr-ai.knowledge.semantic_spread', 0.15));

        return array_slice(array_filter($scores, fn (float $s) => $s >= $min), 0, $limit, true);
    }

    /**
     * @param  list<int>  $chunkIds
     * @param  array<int, float>  $scores
     * @return list<KnowledgeHit>
     */
    private function hits(string $workspaceId, array $chunkIds, array $scores): array
    {
        if ($chunkIds === []) {
            return [];
        }
        $rows = KnowledgeChunk::query()->where('workspace_id', $workspaceId)->whereIn('id', $chunkIds)->get(['id', 'source_id', 'heading', 'text']);
        $sources = KnowledgeSource::query()->where('workspace_id', $workspaceId)->whereIn('id', $rows->pluck('source_id')->unique()->all())
            ->get(['id', 'title', 'kind'])->keyBy('id');
        $out = [];
        foreach ($rows as $row) {
            $source = $sources->get($row->source_id);
            if ($source instanceof KnowledgeSource) {
                $out[] = new KnowledgeHit((int) $row->id, $source->publicId(), $source->title, $source->kind, $row->heading, (string) $row->text, $scores[(int) $row->id] ?? 0.0);
            }
        }

        return $out;
    }
}
