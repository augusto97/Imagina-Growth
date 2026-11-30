<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Data;

/** Un trozo encontrado por `KnowledgeRetriever`: el texto, su sección y de qué fuente salió. */
final class KnowledgeHit
{
    public function __construct(
        public readonly int $chunkId,
        public readonly string $sourceId,
        public readonly string $sourceTitle,
        public readonly string $sourceKind,
        public readonly ?string $heading,
        public readonly string $text,
        public readonly float $score,
    ) {}
}
