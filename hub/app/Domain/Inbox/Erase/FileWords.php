<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Erase;

use Illuminate\Support\Str;

/**
 * Lo que decía un archivo que se borró (0.88.0), para reconocerlo donde la IA lo copió: un resumen, la memoria del cliente, una nota, un
 * ejemplo de corrección. Reconoce tres cosas, sin importar tildes, mayúsculas ni cómo se separan las cifras:
 *
 * - los números de 4 cifras o más (cédula, tarjeta, cuenta, referencia, monto), también por sus últimas 4;
 * - cuatro palabras seguidas (o tres, si una es un número) que digan algo;
 * - un nombre propio de dos palabras.
 *
 * Lo que también está en otro mensaje del chat no cuenta: eso lo dijo la persona aparte y se sigue viendo. En lugar de borrar todo un
 * resumen, tacha con `•••` la parte que venía del archivo.
 */
final class FileWords
{
    public const MARK = '•••';

    /** Palabras que no dicen de qué se habla: con ellas solas no se reconoce nada. */
    private const EMPTY_WORDS = ['para', 'pero', 'como', 'porque', 'cuando', 'donde', 'esta', 'este', 'esto', 'estas', 'estos', 'esos', 'esas', 'ellos', 'ellas', 'usted', 'ustedes', 'tiene',
        'tienen', 'tengo', 'puede', 'pueden', 'puedo', 'quiere', 'quiero', 'hola', 'buenas', 'buenos', 'dias', 'tardes', 'noches', 'gracias', 'favor', 'sobre', 'entre', 'desde', 'hasta', 'tambien',
        'cliente', 'persona', 'foto', 'imagen', 'documento', 'archivo', 'muestra', 'envio', 'mando', 'algo', 'todo', 'toda', 'todos', 'todas', 'muy', 'mas', 'solo', 'cada', 'otro', 'otra', 'unos', 'unas'];

    /** Un número con sus separadores, fuera de una palabra o de un identificador. */
    private const NUMBER = '(?<![\p{L}\p{N}_])\d+(?:[.,\/\- ]\d+)*(?![\p{L}\p{N}_])';

    /**
     * @param  array<array-key, true>  $numbers
     * @param  array<array-key, true>  $phrases
     */
    private function __construct(private readonly array $numbers, private readonly array $phrases) {}

    /**
     * @param  list<string>  $erased  lo que decía el archivo
     * @param  iterable<string>  $kept  lo que se sigue viendo en el chat (y el nombre de la persona)
     */
    public static function of(array $erased, iterable $kept = []): self
    {
        $numbers = $phrases = [];
        foreach ($erased as $text) {
            foreach (self::numbers($text) as [, , $forms]) {
                $numbers += array_fill_keys($forms, true);
            }
            $phrases += self::phrases($text);
        }
        $known = [];
        foreach ($kept as $text) {
            if ($numbers === [] && $phrases === []) {
                break;
            }
            foreach (self::numbers($text) as [, , $forms]) {
                $known += array_fill_keys($forms, true);
            }
            $phrases = array_diff_key($phrases, self::phrases($text));
        }
        // «Cédula 1012345678» no se tacha si ese número también lo escribió por aparte, con puntos o sin ellos.
        $phrases = array_filter($phrases, fn (string $words): bool => array_intersect_key($known, array_flip(explode(' ', $words))) === [], ARRAY_FILTER_USE_KEY);

        return new self(array_diff_key($numbers, $known), $phrases);
    }

    public function isEmpty(): bool
    {
        return $this->numbers === [] && $this->phrases === [];
    }

    public function in(string $text): bool
    {
        return $this->spans($text) !== [];
    }

    /** El texto con `•••` donde repetía el archivo; vacío si no queda nada que leer. */
    public function strike(string $text): string
    {
        $spans = $this->spans($text);
        if ($spans === []) {
            return $text;
        }
        $out = '';
        $at = 0;
        foreach ($spans as [$from, $to]) {
            $out .= substr($text, $at, max(0, $from - $at)).self::MARK;
            $at = max($at, $to);
        }
        $out .= substr($text, $at);
        $out = (string) preg_replace('/•••(?:[\s.,;:·\-–()«»"\'\/$]*•••)+/u', self::MARK, $out);

        return preg_match('/\p{L}/u', $out) === 1 ? $out : '';
    }

    /**
     * Lo mismo, dentro de lo que se guarda como lista o como JSON en un texto (lo que hizo el agente con cada herramienta).
     */
    public function strikeIn(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map($this->strikeIn(...), $value);
        }
        if (is_int($value) || is_float($value)) {
            return $this->in((string) $value) ? null : $value;
        }
        if (! is_string($value) || $value === '') {
            return $value;
        }
        if (in_array($value[0], ['{', '['], true) && is_array($json = json_decode($value, true))) {
            $struck = $this->strikeIn($json);

            return $struck === $json ? $value : (string) json_encode($struck, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return $this->strike($value);
    }

    /** @return list<array{int, int}> desde y hasta dónde (en bytes), en orden y sin encimarse */
    private function spans(string $text): array
    {
        $spans = [];
        if ($this->numbers !== []) {
            foreach (self::numbers($text) as [$from, $to, $forms]) {
                if (array_intersect_key($this->numbers, array_flip($forms)) !== []) {
                    $spans[] = [$from, $to];
                }
            }
        }
        if ($this->phrases !== []) {
            $tokens = self::tokens($text);
            foreach ([4, 3, 2, 1] as $n) {
                foreach (self::windows($tokens, $n) as $i => $words) {
                    if (isset($this->phrases[$words])) {
                        $spans[] = [$tokens[$i][1], $tokens[$i + $n - 1][2]];
                    }
                }
            }
        }
        sort($spans);
        $out = [];
        foreach ($spans as [$from, $to]) {
            $last = array_pop($out);
            if ($last !== null && $from > $last[1]) {
                $out[] = $last;
                $last = null;
            }
            $out[] = $last !== null ? [$last[0], max($last[1], $to)] : [$from, $to];
        }

        return $out;
    }

    /**
     * Los números de un texto, con las formas en que se puede volver a escribir cada uno: junto, sin decimales, sin el indicativo del
     * país y por sus últimas 4 cifras. Un año suelto no identifica nada.
     *
     * @return list<array{int, int, list<string>}>
     */
    private static function numbers(string $text): array
    {
        if (preg_match_all('/'.self::NUMBER.'/u', $text, $found, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }
        $out = [];
        foreach ($found[0] as [$raw, $at]) {
            $forms = [self::digits($raw)];
            if (preg_match('/^(.+)[.,]\d{2}$/', $raw, $whole) === 1) {
                $forms[] = self::digits($whole[1]);
            }
            foreach (preg_split('/\D+/', $raw) ?: [] as $group) {
                $forms[] = $group;
            }
            $joined = ltrim($forms[0], '0');
            if (strlen($joined) > 10) {
                $forms[] = substr($joined, -10);
            }
            if (strlen($joined) >= 8) {
                $forms[] = substr($joined, -4);
            }
            $forms = array_values(array_unique(array_filter($forms, fn (string $f): bool => strlen($f) >= 4 && preg_match('/^(19|20)\d{2}$/', $f) !== 1)));
            if ($forms !== []) {
                $out[] = [$at, $at + strlen($raw), $forms];
            }
        }

        return $out;
    }

    private static function digits(string $raw): string
    {
        return (string) preg_replace('/\D+/', '', $raw);
    }

    /** @return array<array-key, true> las frases con las que se reconoce un texto */
    private static function phrases(string $text): array
    {
        $tokens = self::tokens($text);
        $out = [];
        foreach (self::windows($tokens, 4) as $words) {
            $out[$words] = true;
        }
        foreach (self::windows($tokens, 3) as $words) {
            if (preg_match('/\d/', $words) === 1) {
                $out[$words] = true;
            }
        }
        // Un texto que cabe en dos o tres palabras se reconoce entero.
        if (in_array(count($tokens), [2, 3], true)) {
            foreach (self::windows($tokens, count($tokens)) as $words) {
                $out[$words] = true;
            }
        }
        foreach ($tokens as $i => [$word, , $end, $capital]) {
            // «Pedro Pérez»; y una referencia con letras y números («M1234567»).
            $next = $tokens[$i + 1] ?? null;
            if ($capital && $next !== null && $next[3] && $next[1] - $end === 1) {
                $out[$word.' '.$next[0]] = true;
            }
            if (preg_match('/[a-z]/', $word) === 1 && preg_match_all('/\d/', $word) >= 4) {
                $out[$word] = true;
            }
        }

        return $out;
    }

    /**
     * Las tandas de `$n` palabras seguidas, con dónde empieza cada una. De tres o cuatro, solo las que dicen algo.
     *
     * @param  list<array{string, int, int, bool}>  $tokens
     * @return iterable<int, string>
     */
    private static function windows(array $tokens, int $n): iterable
    {
        for ($i = 0, $last = count($tokens) - $n; $i <= $last; $i++) {
            $words = [];
            $telling = 0;
            for ($j = $i; $j < $i + $n; $j++) {
                $words[] = $word = $tokens[$j][0];
                $telling += preg_match('/\d/', $word) === 1 || (strlen($word) >= 4 && ! in_array($word, self::EMPTY_WORDS, true)) ? 1 : 0;
            }
            if ($n <= 2 || $telling >= 2) {
                yield $i => implode(' ', $words);
            }
        }
    }

    /**
     * Cada palabra sin tildes ni mayúsculas (un número, sin separadores), dónde empieza, dónde termina y si iba con mayúscula.
     *
     * @return list<array{string, int, int, bool}>
     */
    private static function tokens(string $text): array
    {
        if (preg_match_all('/'.self::NUMBER.'|[\p{L}\p{M}\p{N}]+/u', $text, $found, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }

        return array_map(fn (array $m): array => [preg_match('/^\d+\D/', $m[0]) === 1 && preg_match('/\p{L}/u', $m[0]) !== 1 ? self::digits($m[0]) : strtolower(Str::ascii($m[0])),
            $m[1], $m[1] + strlen($m[0]), preg_match('/^\p{Lu}\p{L}{2,}/u', $m[0]) === 1], $found[0]);
    }
}
