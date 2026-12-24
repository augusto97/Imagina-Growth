<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Support;

use App\Domain\Knowledge\Contracts\KnowledgeRetriever;
use App\Domain\Knowledge\Data\KnowledgeHit;
use App\Domain\Knowledge\Models\KnowledgeChunk;
use App\Domain\Knowledge\Models\KnowledgeSource;
use Illuminate\Support\Collection;

/**
 * Búsqueda por palabras, sin costo por consulta (docs/inteligencia.md §6.8):
 *
 * 1. La pregunta pasa por `KnowledgeText::terms` (la misma normalización que el texto guardado).
 * 2. FULLTEXT de MariaDB en modo booleano (`envio* medellin*`) trae hasta 40 candidatos del espacio de trabajo.
 *    Si no trae nada (InnoDB no ve las filas sin confirmar de una transacción, ni palabras de menos de 3 letras), se
 *    recorre con `LIKE` hasta 400 trozos: con una biblioteca chica es igual de barato.
 * 3. Se ordena en PHP: cuántas palabras de la pregunta tiene cada trozo (cobertura), qué tan raras son entre los
 *    candidatos (idf), cuántas veces aparecen y si están en el título de la sección.
 *
 * Devuelve como mucho `$limit` trozos y `igr-ai.knowledge.max_result_words` palabras en total, sin las órdenes escondidas que traiga una
 * página o un archivo (`KnowledgeHits`, 0.87.0).
 */
final class KeywordRetriever implements KnowledgeRetriever
{
    private const CANDIDATES = 40;

    private const SCAN_LIMIT = 400;

    public function search(string $workspaceId, string $query, int $limit = 4): array
    {
        return self::cap(KnowledgeHits::safe($workspaceId, $this->rank($workspaceId, $query, $limit)), $limit);
    }

    /**
     * Los mejores trozos sin el tope de palabras (para mezclarlos con los de la búsqueda por significado, 0.7.0).
     *
     * @return list<KnowledgeHit>
     */
    public function rank(string $workspaceId, string $query, int $limit): array
    {
        $terms = KnowledgeText::terms($query);
        if ($terms === []) {
            return [];
        }
        $rows = $this->candidates($workspaceId, $terms);
        if ($rows->isEmpty()) {
            return [];
        }

        $docs = [];
        $df = array_fill_keys($terms, 0);
        foreach ($rows as $row) {
            $tokens = explode(' ', (string) $row->search_text);
            $headingTokens = $row->heading !== null ? explode(' ', KnowledgeText::normalize((string) $row->heading)) : [];
            $tf = [];
            foreach ($terms as $term) {
                $tf[$term] = [self::count($tokens, $term), self::count($headingTokens, $term) > 0];
                if ($tf[$term][0] > 0 || $tf[$term][1]) {
                    $df[$term]++;
                }
            }
            $docs[] = ['row' => $row, 'tf' => $tf];
        }

        $n = count($docs);
        $scored = [];
        foreach ($docs as $doc) {
            $matched = 0;
            $score = 0.0;
            foreach ($terms as $term) {
                [$count, $inHeading] = $doc['tf'][$term];
                if ($count === 0 && ! $inHeading) {
                    continue;
                }
                $matched++;
                $idf = log(1 + $n / max(1, $df[$term]));
                $score += $idf * (1 + log(1 + $count)) + ($inHeading ? $idf * 1.5 : 0.0);
            }
            if ($matched === 0) {
                continue;
            }
            $scored[] = ['row' => $doc['row'], 'matched' => $matched, 'score' => $score * (0.5 + $matched / count($terms))];
        }
        if ($scored === []) {
            return [];
        }
        // Con preguntas de varias palabras, un trozo que solo comparte una («precio») no basta si otro comparte más.
        $best = max(array_column($scored, 'matched'));
        $floor = count($terms) >= 3 ? min(2, $best) : 1;
        $scored = array_values(array_filter($scored, fn (array $s) => $s['matched'] >= max($floor, $best - 1)));
        usort($scored, fn (array $a, array $b) => $b['score'] <=> $a['score']);

        $sources = KnowledgeSource::query()->where('workspace_id', $workspaceId)
            ->whereIn('id', array_values(array_unique(array_map(fn (array $s) => (string) $s['row']->source_id, $scored))))
            ->get(['id', 'title', 'kind'])->keyBy('id');
        $hits = [];
        foreach ($scored as $s) {
            /** @var KnowledgeChunk $row */
            $row = $s['row'];
            $source = $sources->get($row->source_id);
            if (! $source instanceof KnowledgeSource) {
                continue;
            }
            $hits[] = new KnowledgeHit((int) $row->id, $source->publicId(), $source->title, $source->kind, $row->heading, (string) $row->text, round($s['score'], 3));
            if (count($hits) >= $limit) {
                break;
            }
        }

        return $hits;
    }

    /**
     * Como mucho `$limit` trozos y `igr-ai.knowledge.max_result_words` palabras en total (siempre al menos uno).
     *
     * @param  list<KnowledgeHit>  $hits
     * @return list<KnowledgeHit>
     */
    public static function cap(array $hits, int $limit): array
    {
        $maxWords = (int) config('igr-ai.knowledge.max_result_words', 700);
        $out = [];
        $words = 0;
        foreach ($hits as $hit) {
            $count = KnowledgeText::wordCount($hit->text);
            if ($out !== [] && $words + $count > $maxWords) {
                break;
            }
            $words += $count;
            $out[] = $hit;
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $terms
     * @return Collection<int, KnowledgeChunk>
     */
    private function candidates(string $workspaceId, array $terms): Collection
    {
        $columns = ['id', 'source_id', 'heading', 'text', 'search_text'];
        $boolean = KnowledgeText::booleanQuery($terms);
        if ($boolean !== '') {
            $rows = KnowledgeChunk::query()->where('workspace_id', $workspaceId)
                ->whereFullText('search_text', $boolean, ['mode' => 'boolean'])->limit(self::CANDIDATES)->get($columns);
            if ($rows->isNotEmpty()) {
                return $rows;
            }
        }

        return KnowledgeChunk::query()->where('workspace_id', $workspaceId)
            ->where(function ($q) use ($terms) {
                foreach ($terms as $term) {
                    $q->orWhere('search_text', 'like', '%'.$term.'%');
                }
            })->orderBy('id')->limit(self::SCAN_LIMIT)->get($columns);
    }

    /** @param list<string> $tokens */
    private static function count(array $tokens, string $term): int
    {
        $n = 0;
        $prefix = strlen($term) >= 4;
        foreach ($tokens as $token) {
            if ($token === $term || ($prefix && str_starts_with($token, $term))) {
                $n++;
            }
        }

        return $n;
    }
}
