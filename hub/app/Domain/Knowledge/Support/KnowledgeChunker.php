<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Support;

use App\Domain\Knowledge\Data\ExtractedText;

/**
 * Parte una fuente en trozos de ~300 palabras (~400–500 tokens en español, `igr-ai.knowledge.chunk_words`), cada uno
 * con el título de su sección (o el de la fuente). Un trozo nunca cruza de una sección a otra; un párrafo largo se
 * corta por frases y una frase enorme por palabras. Un final de sección muy corto se une al trozo anterior de la misma
 * sección. Así el agente recibe pedazos que se entienden solos y la respuesta de la herramienta sale barata.
 */
final class KnowledgeChunker
{
    public const MAX_CHUNKS = 2000;

    /** @return list<array{heading: string, text: string, words: int}> */
    public function chunk(ExtractedText $doc, string $fallbackHeading): array
    {
        $target = (int) config('igr-ai.knowledge.chunk_words.target', 300);
        $max = max($target, (int) config('igr-ai.knowledge.chunk_words.max', 380));
        $min = (int) config('igr-ai.knowledge.chunk_words.min', 40);
        $fallback = mb_substr(trim($fallbackHeading), 0, 255);

        /** @var list<array{heading: string, text: string, words: int}> $chunks */
        $chunks = [];
        $heading = $fallback;
        $buffer = [];
        $words = 0;
        foreach ($doc->blocks as $block) {
            $text = trim($block['text']);
            if ($text === '') {
                continue;
            }
            if ($block['heading']) {
                self::flush($chunks, $buffer, $words, $heading, $min, $max);
                [$buffer, $words] = [[], 0];
                $heading = mb_substr($text, 0, 255);

                continue;
            }
            foreach (self::pieces($text, $max) as $piece) {
                $n = KnowledgeText::wordCount($piece);
                if ($buffer !== [] && $words + $n > $target) {
                    self::flush($chunks, $buffer, $words, $heading, $min, $max);
                    [$buffer, $words] = [[], 0];
                }
                $buffer[] = $piece;
                $words += $n;
            }
            if (count($chunks) >= self::MAX_CHUNKS) {
                break;
            }
        }
        self::flush($chunks, $buffer, $words, $heading, $min, $max);

        return array_slice($chunks, 0, self::MAX_CHUNKS);
    }

    /**
     * Cierra el trozo en curso. Uno muy corto se une al anterior si es de la misma sección y cabe.
     *
     * @param  list<array{heading: string, text: string, words: int}>  $chunks
     * @param  list<string>  $buffer
     */
    private static function flush(array &$chunks, array $buffer, int $words, string $heading, int $min, int $max): void
    {
        $text = trim(implode("\n", $buffer));
        if ($text === '') {
            return;
        }
        $last = count($chunks) - 1;
        if ($words < $min && $last >= 0 && $chunks[$last]['heading'] === $heading && $chunks[$last]['words'] + $words <= $max) {
            $chunks[$last]['text'] .= "\n".$text;
            $chunks[$last]['words'] += $words;

            return;
        }
        $chunks[] = ['heading' => $heading, 'text' => $text, 'words' => $words];
    }

    /** @return list<string> el párrafo tal cual o, si pasa del máximo, por frases (y una frase enorme, por palabras) */
    private static function pieces(string $text, int $max): array
    {
        if (KnowledgeText::wordCount($text) <= $max) {
            return [$text];
        }
        $out = [];
        $current = '';
        foreach (preg_split('/(?<=[.!?;])\s+/u', $text) ?: [$text] as $sentence) {
            if (KnowledgeText::wordCount($sentence) > $max) {
                if ($current !== '') {
                    $out[] = $current;
                    $current = '';
                }
                $parts = preg_split('/\s+/u', $sentence) ?: [];
                foreach (array_chunk($parts, max(1, $max)) as $slice) {
                    $out[] = implode(' ', $slice);
                }

                continue;
            }
            $candidate = $current === '' ? $sentence : $current.' '.$sentence;
            if (KnowledgeText::wordCount($candidate) > $max) {
                $out[] = $current;
                $current = $sentence;
            } else {
                $current = $candidate;
            }
        }
        if ($current !== '') {
            $out[] = $current;
        }

        return $out;
    }
}
