<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Support;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Topes de la base de conocimiento: el plan manda si define `knowledge_sources` o `knowledge_words` (Entitlements);
 * si no, los de `igr-ai.knowledge`. La ficha tiene su tope de palabras propio (va en cada respuesta del agente).
 */
final class KnowledgeLimits
{
    public function __construct(private readonly Entitlements $entitlements) {}

    public function maxSources(Workspace $workspace): int
    {
        return $this->entitlements->limit($workspace, 'knowledge_sources') ?? (int) config('igr-ai.knowledge.max_sources', 200);
    }

    public function maxWords(Workspace $workspace): int
    {
        return $this->entitlements->limit($workspace, 'knowledge_words') ?? (int) config('igr-ai.knowledge.max_words', 300000);
    }

    public static function profileWords(): int
    {
        return (int) config('igr-ai.knowledge.profile_words', 3000);
    }

    public static function maxFileBytes(): int
    {
        return (int) config('igr-ai.knowledge.max_file_mb', 10) * 1024 * 1024;
    }

    /** @return array{sources: int, words: int, max_sources: int, max_words: int} */
    public function usage(Workspace $workspace): array
    {
        $row = KnowledgeSource::query()->where('workspace_id', $workspace->id)->selectRaw('COUNT(*) as n, COALESCE(SUM(words), 0) as w')->first();

        return [
            'sources' => (int) ($row?->getAttribute('n') ?? 0), 'words' => (int) ($row?->getAttribute('w') ?? 0),
            'max_sources' => $this->maxSources($workspace), 'max_words' => $this->maxWords($workspace),
        ];
    }

    public function canAddSources(Workspace $workspace, int $count = 1): bool
    {
        return KnowledgeSource::query()->where('workspace_id', $workspace->id)->count() + $count <= $this->maxSources($workspace);
    }

    /** ¿Cabe una fuente con estas palabras? (sin contar lo que ya ocupaba esa misma fuente) */
    public function fitsWords(Workspace $workspace, int $words, ?string $exceptSourceId = null): bool
    {
        $used = (int) KnowledgeSource::query()->where('workspace_id', $workspace->id)
            ->when($exceptSourceId !== null, fn ($q) => $q->where('id', '!=', $exceptSourceId))->sum('words');

        return $used + $words <= $this->maxWords($workspace);
    }
}
