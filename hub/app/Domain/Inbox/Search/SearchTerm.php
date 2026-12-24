<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Search;

use Normalizer;

/**
 * Qué se busca en un chat y cuándo un texto lo tiene (0.88.0, docs/diseno/equipo-en-orden.md §8.3): sin importar tildes, mayúsculas ni cómo
 * se escriben los números («45000» encuentra «$ 45.000»; «3001234567», «300 123 4567»). Con varias palabras tienen que estar todas, en
 * cualquier orden. Una de una o dos letras cuenta solo al empezar una palabra: «la» no sale en «hola».
 *
 * La pantalla resalta con la misma regla (`features/inbox/search/fold.ts`): los ejemplos de `tests/fixtures/inbox/chat-search.json` se
 * comprueban en los dos lados.
 */
final readonly class SearchTerm
{
    public const MAX = 80;

    /** Con menos, casi todo el chat lo tiene. */
    private const MIN_BYTES = 2;

    private const SHORT = 2;

    /** @param  list<string>  $words */
    private function __construct(public array $words) {}

    /** null: es muy corto para buscar. */
    public static function of(string $typed): ?self
    {
        $words = [];
        foreach (explode(' ', self::fold($typed)) as $word) {
            $words[] = (string) preg_replace('/^[^\p{L}\p{N}\p{S}]+|[^\p{L}\p{N}\p{S}]+$/u', '', $word);
        }
        $words = array_values(array_unique(array_filter($words, fn (string $w): bool => $w !== '')));

        return strlen(implode('', $words)) >= self::MIN_BYTES ? new self($words) : null;
    }

    public function in(string $text): bool
    {
        $text = self::fold($text);
        foreach ($this->words as $word) {
            $found = mb_strlen($word) <= self::SHORT && preg_match('/^[\p{L}\p{N}]+$/u', $word) === 1
                ? preg_match('/(?<![\p{L}\p{N}])'.$word.'/u', $text) === 1
                : str_contains($text, $word);
            if (! $found) {
                return false;
            }
        }

        return true;
    }

    public static function fold(string $text): string
    {
        if (preg_match('/[^\x00-\x7F]/', $text) === 1) {
            $text = (string) preg_replace('/\p{M}+/u', '', Normalizer::normalize($text, Normalizer::FORM_KD) ?: $text);
        }
        $text = (string) preg_replace('/\s+/u', ' ', mb_strtolower($text));

        return (string) preg_replace(['/\$ ?(?=[0-9])/', '/(?<=[0-9])[ .,\-](?=[0-9])/'], '', $text);
    }
}
