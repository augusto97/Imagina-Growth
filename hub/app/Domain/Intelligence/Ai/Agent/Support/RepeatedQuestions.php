<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Knowledge\Support\KnowledgeText;

/**
 * Que el agente no vuelva a preguntar lo que ya preguntó y la persona ya contestó (0.12.0, inteligencia.md §6.7).
 *
 * `find()` toma las preguntas de la respuesta nueva y las compara con las que el agente ya hizo en la conversación y
 * que tuvieron respuesta de la persona después (al menos un mensaje suyo). Compara por palabras con contenido
 * (`KnowledgeText::terms`, sin tildes ni palabras vacías) y, para que «empezarían» y «empezaríamos» cuenten igual, por
 * sus primeras cinco letras: si comparten al menos dos y cubren el 60 % de la pregunta más corta, es la misma pregunta.
 * Sin IA y sin datos: `SalesAgent` lo suma a la única corrección del turno («ya lo preguntaste, usa lo que respondió»).
 */
final class RepeatedQuestions
{
    private const MIN_SHARED = 2;

    private const MIN_COVERAGE = 0.6;

    /**
     * @param  list<array{role: string, content: mixed}>  $history  la conversación antes de la respuesta
     * @return list<string> las preguntas de la respuesta que ya se hicieron (tal como las escribió ahora)
     */
    public static function find(string $reply, array $history): array
    {
        $asked = [];
        $answered = false;
        // De la más nueva a la más vieja: una pregunta cuenta si después hubo un mensaje de la persona.
        foreach (array_reverse($history) as $m) {
            $content = is_string($m['content'] ?? null) ? $m['content'] : '';
            if (($m['role'] ?? '') === 'user') {
                $answered = $answered || trim($content) !== '';

                continue;
            }
            if ($answered) {
                foreach (self::questions($content) as $q) {
                    $keys = self::keys($q);
                    if (count($keys) >= self::MIN_SHARED) {
                        $asked[] = $keys;
                    }
                }
            }
        }
        if ($asked === []) {
            return [];
        }
        $out = [];
        foreach (self::questions($reply) as $q) {
            $keys = self::keys($q);
            if (count($keys) < self::MIN_SHARED) {
                continue;
            }
            foreach ($asked as $before) {
                if (self::same($keys, $before)) {
                    $out[] = $q;

                    break;
                }
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Las preguntas de un texto: lo que va entre «¿» y «?» (o la frase que termina en «?»).
     *
     * @return list<string>
     */
    public static function questions(string $text): array
    {
        $out = [];
        foreach (preg_split('/(?<=[?!.])\s+|\n+/u', $text) ?: [] as $sentence) {
            $sentence = trim($sentence);
            $end = mb_strrpos($sentence, '?');
            if ($end === false) {
                continue;
            }
            $start = mb_strrpos(mb_substr($sentence, 0, $end), '¿');
            $q = trim(mb_substr($sentence, $start !== false ? $start + 1 : 0, $end - ($start !== false ? $start + 1 : 0)));
            if ($q !== '') {
                $out[] = mb_substr($q, 0, 160);
            }
        }

        return $out;
    }

    /** @return list<string> las palabras con contenido, recortadas a sus primeras cinco letras */
    private static function keys(string $question): array
    {
        return array_values(array_unique(array_map(fn (string $t) => mb_substr($t, 0, 5), KnowledgeText::terms($question))));
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private static function same(array $a, array $b): bool
    {
        $shared = count(array_intersect($a, $b));

        return $shared >= self::MIN_SHARED && $shared / max(1, min(count($a), count($b))) >= self::MIN_COVERAGE;
    }
}
