<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments;

use App\Domain\Intelligence\Ai\Agent\Support\UnfilledBlanks;
use App\Domain\Intelligence\Ai\Support\LinkGuard;
use App\Domain\Intelligence\Ai\Support\NumberValidator;

/**
 * Lo que se revisa de **todo** texto que la IA escribe para un comentario, salga solo, quede para aprobar o sea un borrador
 * (0.86.0): que no invente cifras ni enlaces, que no use una palabra que el negocio no quiere y que no se pase del largo. Lo
 * revisa el código, no la IA.
 */
final class CommentCheck
{
    /** Los motivos, del más al menos importante: el primero es el que se le cuenta al equipo. */
    public const REASONS = ['numbers', 'words', 'long'];

    public function __construct(private readonly NumberValidator $numbers) {}

    /**
     * Lo que impide usar el texto, por motivo y en palabras para que la IA lo corrija; vacío si se puede usar.
     *
     * @param  list<string>  $facts  lo que el negocio sabe y puede decir (nunca el comentario)
     * @param  list<string>  $ownHosts  sus dominios (`LinkGuard::ownHosts`)
     * @param  list<string>  $banned  palabras que nunca usa
     * @return array<string, string>
     */
    public function problems(string $text, array $facts, array $ownHosts, int $max, array $banned = []): array
    {
        $out = [];
        $figures = $this->figures($text, $facts, $ownHosts);
        if ($figures !== []) {
            $out['numbers'] = implode('; ', $figures);
        }
        $words = self::bannedIn($text, $banned);
        if ($words !== []) {
            $out['words'] = 'palabras que el negocio no quiere: '.implode(', ', $words);
        }
        if (mb_strlen($text) > $max) {
            $out['long'] = "quedó muy largo: máximo {$max} letras";
        }

        return $out;
    }

    /**
     * Las cifras y los enlaces que no están en los hechos (CLAUDE.md §3.6), las marcas de `PiiScrubber`, que no le dicen nada
     * a quien las lee, y los espacios que el negocio no ha llenado («[precio]», 0.89.0, `UnfilledBlanks`).
     *
     * @param  list<string>  $facts
     * @param  list<string>  $ownHosts
     * @return list<string>
     */
    public function figures(string $text, array $facts, array $ownHosts): array
    {
        $out = [];
        $check = $this->numbers->exact($text, $facts);
        if (! $check->ok()) {
            $out[] = 'cifras que no estaban: '.implode(', ', $check->unknown);
        }
        $links = LinkGuard::unknown($text, $facts, $ownHosts);
        if ($links !== []) {
            $out[] = 'enlaces que no estaban: '.implode(', ', $links);
        }
        if (preg_match_all('/\[(?:correo|tel[eé]fono)\]/iu', $text, $marks) > 0) {
            $out[] = 'un dato tapado: '.implode(', ', array_unique($marks[0]));
        }
        $blanks = array_diff(UnfilledBlanks::in($text), $marks[0]);
        if ($blanks !== []) {
            $out[] = 'un dato que el negocio no ha escrito, entre corchetes: '.implode(', ', $blanks);
        }

        return $out;
    }

    /**
     * Las palabras prohibidas que trae el texto: por palabra completa, sin contar mayúsculas ni tildes, también en plural; un
     * emoji, tal cual.
     *
     * @param  list<string>  $banned
     * @return list<string>
     */
    public static function bannedIn(string $text, array $banned): array
    {
        $plain = CommentReplies::text($text);
        $symbols = fn (string $value): string => (string) preg_replace('/[\x{FE0F}\x{1F3FB}-\x{1F3FF}]/u', '', $value);

        return array_values(array_filter($banned, function (string $word) use ($text, $plain, $symbols): bool {
            $key = CommentReplies::text($word);

            return $key === '' ? str_contains($symbols($text), $symbols($word)) : preg_match("/\\b{$key}(?:s|es)?\\b/", $plain) === 1;
        }));
    }
}
