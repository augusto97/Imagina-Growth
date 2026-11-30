<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Data;

/**
 * Lo que sale de leer una fuente: su título (si lo trae) y los bloques en orden, cada uno un título de sección o un
 * párrafo. El `KnowledgeChunker` los junta en trozos.
 */
final class ExtractedText
{
    /** @param list<array{heading: bool, text: string}> $blocks */
    public function __construct(public readonly ?string $title, public readonly array $blocks) {}

    public function isEmpty(): bool
    {
        foreach ($this->blocks as $block) {
            if (! $block['heading'] && trim($block['text']) !== '') {
                return false;
            }
        }

        return true;
    }
}
