<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Support;

use App\Domain\Sheets\Data\SheetMatches;

/**
 * Buscar en una hoja (0.90.0, docs/diseno/conexiones-abiertas.md §2.3). Lo hace el código, no la IA. De mejor a peor:
 *
 * 1. **Igual** (`equal`): la celda dice eso mismo, sin contar tildes, mayúsculas, plurales, ceros a la izquierda ni cómo se escribió la medida.
 * 2. **Contiene** (`contains`): están todas las palabras, en cualquier orden. Si no hay ninguna fila así, con lo que dice su sección («pintura
 *    blanca» es la «Blanca galón» de PINTURAS), con las abreviadas con punto («cem. gris») o con otro género («cemento blanca»), y por
 *    último la sección entera («¿qué pinturas tienen?»).
 * 3. **Parecida** (`similar`): comparte palabras o está mal escrita. **No es lo que se buscó**: se pregunta por ella, nunca se contesta
 *    con su precio.
 *
 * Un número coincide entero o no coincide: la referencia 123 no es la 1234, ni 50 kg son 50 g.
 */
final class SheetSearch
{
    public const LIMIT = 5;

    /** No dicen nada de lo que se busca. */
    private const STOP = ['el', 'la', 'los', 'las', 'lo', 'un', 'una', 'unos', 'unas', 'de', 'del', 'en', 'para', 'por', 'x', 'y', 'al', 'su', 'sus', 'que', 'me', 'mi', 'se', 'cu'];

    /** Las de una pregunta: cuentan solo si alguna fila las tiene. */
    private const SOFT = ['con', 'precio', 'precios', 'cuanto', 'cuanta', 'cuantos', 'cuesta', 'cuestan', 'vale', 'valen', 'valor', 'costo', 'tiene', 'tienen', 'tienes', 'hay', 'queda', 'quedan',
        'quiero', 'quisiera', 'busco', 'necesito', 'ref', 'referencia', 'cod', 'codigo', 'sku', 'producto', 'articulo', 'item', 'numero', 'num', 'no', 'disponible', 'disponibles', 'favor', 'porfa',
        'hola', 'buenas', 'buenos', 'dias', 'tardes', 'info', 'informacion', 'cual', 'es', 'son', 'ese', 'esa', 'este', 'esta', 'ustedes', 'venden', 'manejan', 'gracias', 'si', 'dame', 'puede', 'pueden'];

    private const SAME = 4;

    /** Con punto en alguno de los dos lados, u otro género. */
    private const SHORT = 3;

    private const TYPO = 2;

    /** Parecida: al menos esta parte de lo que se pidió. */
    private const ENOUGH = 0.5;

    /** ¿Hay algo que buscar? Una letra suelta o «¿tienen?» no alcanzan. */
    public static function usable(string $query): bool
    {
        $pieces = array_diff(self::pieces($query), self::STOP, self::SOFT);

        return $pieces !== [] && (count($pieces) > 1 || strlen((string) reset($pieces)) > 1 || SheetText::isNumber((string) reset($pieces)));
    }

    /** Lo que dice un texto sin cómo se escribió: «2 bultos de Cemento gris» y «2 bulto cementos grises» son lo mismo. */
    public static function gist(string $text): string
    {
        $words = array_map(function (string $p): string {
            $root = SheetText::isNumber($p) ? $p : rtrim(rtrim($p, '~'), 'es');

            return $root === '' ? $p : (str_ends_with($root, 'c') ? substr($root, 0, -1).'z' : $root);
        }, array_diff(self::pieces($text), self::STOP));

        return implode(' ', $words);
    }

    /** @param list<int> $columns dónde busca */
    public static function find(SheetTable $table, string $query, array $columns, int $limit = self::LIMIT): SheetMatches
    {
        $asked = self::pieces($query);
        if ($asked === [] || $columns === [] || $table->items === []) {
            return new SheetMatches('none');
        }
        [$cells, $sections] = self::written($table, $columns);
        $pieces = array_map(fn (array $row): array => $row === [] ? [] : explode(' ', implode(' ', $row)), $cells);
        $words = [];
        foreach ([$pieces, $sections] as $lines) {
            foreach ($lines as $line) {
                foreach ($line as $piece) {
                    $words[$piece] = true;
                }
            }
        }
        $said = self::said($asked);
        // Las palabras de la pregunta cuentan si la hoja las usa; si con ellas no hay nada, sin ellas.
        $strict = array_values(array_filter($said, fn (string $p): bool => ! in_array($p, self::SOFT, true) || isset($words[$p])));
        $loose = array_values(array_filter($said, fn (string $p): bool => ! in_array($p, self::SOFT, true)));
        $equal = self::equal($cells, $asked) + ($strict !== [] ? self::equal($cells, $strict) : []);
        if ($equal !== [] && self::isCode($strict)) {
            // Pidió una referencia y está: otra que la contiene («P-1234» por «1234») es otra cosa.
            return self::best($table, array_keys($equal), [], $limit) ?? new SheetMatches('none');
        }
        foreach ($strict === $loose || $loose === [] ? [$strict] : [$strict, $loose] as $wanted) {
            if ($wanted === []) {
                continue;
            }
            $likeness = self::likenesses($wanted, array_map(strval(...), array_keys($words)));
            // En la fila; en la fila y su sección; con abreviaturas u otro género; y la sección entera («¿qué bebidas tienen?»).
            foreach ([[self::SAME, false, 1], [self::SAME, true, 1], [self::SHORT, true, 1], [self::SAME, true, 0]] as [$least, $withSection, $own]) {
                $found = [];
                foreach ($pieces as $i => $row) {
                    if (! isset($equal[$i]) && self::has($wanted, $row, $withSection ? $sections[$i] : [], $likeness, $least, $own) && ! self::opposite($asked, $row)) {
                        $found[$i] = $own === 0 ? 0 : count($row);
                    }
                }
                $answer = self::best($table, array_keys($equal), $found, $limit);
                if ($answer !== null) {
                    return $answer;
                }
            }
        }

        return self::similar($table, $loose !== [] ? $loose : $strict, $pieces, $words, $limit);
    }

    /** @return list<string> */
    private static function pieces(string $text): array
    {
        $line = SheetText::lines([$text])[0];

        return $line === '' ? [] : explode(' ', $line);
    }

    /**
     * Lo que se pidió, sin lo que no dice nada. Una letra suelta cuenta si es lo último («vitamina a») o de una referencia («C-50»).
     *
     * @param  list<string>  $asked
     * @return list<string>
     */
    private static function said(array $asked): array
    {
        $last = count($asked) - 1;
        $code = fn (int $i): bool => ! in_array($asked[$i], ['a', 'e', 'o', 'u'], true) && (SheetText::isNumber($asked[$i + 1] ?? '') || SheetText::isNumber($asked[$i - 1] ?? ''));
        $said = array_values(array_filter($asked, fn (string $p, int $i): bool => ! in_array($p, self::STOP, true) && (strlen($p) > 1 || SheetText::isNumber($p) || $i === $last || $code($i)), ARRAY_FILTER_USE_BOTH));

        return $said !== [] ? $said : $asked;
    }

    /**
     * ¿Es una referencia? Tiene un número y ninguna palabra de verdad.
     *
     * @param  list<string>  $wanted
     */
    private static function isCode(array $wanted): bool
    {
        $numbers = array_filter($wanted, SheetText::isNumber(...));

        return $numbers !== [] && array_filter(array_diff($wanted, $numbers), fn (string $p): bool => strlen($p) > 3) === [];
    }

    /**
     * Lo escrito en las columnas donde se busca, y lo que dice de cada fila su sección.
     *
     * @param  non-empty-list<int>  $columns
     * @return array{0: array<int, list<string>>, 1: array<int, list<string>>}
     */
    private static function written(SheetTable $table, array $columns): array
    {
        $first = min($columns);
        $texts = $where = [];
        foreach ($table->items as $i => $item) {
            foreach ($columns as $c) {
                if (($text = $table->name($i, $c)) !== '') {
                    $texts[] = $text;
                    $where[] = [0, $i];
                }
            }
            // Un título de sección va en la columna donde se busca o antes; más a la derecha es una nota, y puede ser de una que no se dice.
            if ($item['section'] !== null && $item['section']['column'] <= $first) {
                $texts[] = $item['section']['text'];
                $where[] = [1, $i];
            }
        }
        $out = [array_fill(0, count($table->items), []), array_fill(0, count($table->items), [])];
        foreach (SheetText::lines($texts) as $k => $line) {
            if ($line !== '') {
                [$kind, $i] = $where[$k];
                $out[$kind][$i][] = $line;
            }
        }
        $out[1] = array_map(fn (array $lines): array => $lines === [] ? [] : explode(' ', implode(' ', $lines)), $out[1]);

        return $out;
    }

    /**
     * Las filas donde una celda (o todas juntas) dice eso mismo.
     *
     * @param  array<int, list<string>>  $cells
     * @param  list<string>  $asked
     * @return array<int, true>
     */
    private static function equal(array $cells, array $asked): array
    {
        $plain = fn (array $pieces): array => array_map(fn (string $p): string => self::forms(rtrim($p, '~'))[0], array_values(array_diff($pieces, self::STOP)) ?: $pieces);
        $wanted = $plain($asked);
        $squashed = implode('', $wanted);
        $out = [];
        foreach ($cells as $i => $lines) {
            foreach (count($lines) > 1 ? [...$lines, implode(' ', $lines)] : $lines as $line) {
                // Con el largo basta para descartar casi todas.
                if (abs(strlen($line) - strlen($squashed)) > strlen($squashed) + 24) {
                    continue;
                }
                $here = $plain(explode(' ', $line));
                if ($here === $wanted || (strlen($squashed) > 3 && implode('', $here) === $squashed)) {
                    $out[$i] = true;
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * Cuánto se parece cada palabra de la hoja a cada una de las que se pidieron. Se mira una vez por palabra distinta.
     *
     * @param  list<string>  $wanted
     * @param  list<string>  $words
     * @return list<array<string, int>>
     */
    private static function likenesses(array $wanted, array $words): array
    {
        return array_map(function (string $asked) use ($words): array {
            $out = [];
            foreach ($words as $word) {
                $like = self::likeness($asked, $word);
                if ($like > 0) {
                    $out[$word] = $like;
                }
            }

            return $out;
        }, $wanted);
    }

    private static function likeness(string $asked, string $word): int
    {
        if (SheetText::isNumber($asked) || SheetText::isNumber($word)) {
            return SheetText::isNumber($asked) && SheetText::isNumber($word) && self::sameNumber($asked, $word) ? self::SAME : 0;
        }
        $a = rtrim($asked, '~');
        $w = rtrim($word, '~');
        if ($a === $w || array_intersect(self::forms($a), self::forms($w)) !== []) {
            return self::SAME;
        }
        // «cem.» es el comienzo de «cemento»; en la hoja también pueden escribir «Cem.».
        if (($a !== $asked && strlen($a) >= 2 && str_starts_with($w, $a)) || ($w !== $word && strlen($w) >= 2 && str_starts_with($a, $w))) {
            return self::SHORT;
        }
        if (strlen($a) < 4 || strlen($w) < 4) {
            return strlen($a) === 3 && str_starts_with($w, $a) ? self::TYPO : 0;
        }
        foreach (self::forms($a) as $x) {
            foreach (self::forms($w) as $y) {
                if (strlen($x) === strlen($y) && substr($x, 0, -1) === substr($y, 0, -1) && in_array(substr($x, -1).substr($y, -1), ['oa', 'ao'], true)) {
                    return self::SHORT;
                }
            }
        }
        if (str_starts_with($w, $a) || self::sound($a) === self::sound($w)) {
            return self::TYPO;
        }

        return abs(strlen($a) - strlen($w)) <= 2 && levenshtein($a, $w) <= (min(strlen($a), strlen($w)) >= 7 ? 2 : 1) ? self::TYPO : 0;
    }

    /** El mismo número, con ceros a la izquierda o sin ellos. La medida tiene que ser la misma, o faltar en uno de los dos lados. */
    private static function sameNumber(string $a, string $b): bool
    {
        [$n, $unit] = self::measure($a);
        [$m, $other] = self::measure($b);

        return ltrim($n, '0') === ltrim($m, '0') && ($unit === $other || $unit === '' || $other === '');
    }

    /** @return array{0: string, 1: string} */
    private static function measure(string $piece): array
    {
        $digits = strspn($piece, '0123456789_|');

        return [substr($piece, 0, $digits), substr($piece, $digits)];
    }

    /**
     * La palabra y lo que queda sin el plural. La primera es la que sirve para comparar: la más corta.
     *
     * @return non-empty-list<string>
     */
    private static function forms(string $word): array
    {
        if (SheetText::isNumber($word)) {
            $short = ltrim($word, '0');

            return $short === '' || $short === $word ? [$word] : [$short, $word];
        }
        $out = [$word];
        if (strlen($word) > 3 && str_ends_with($word, 's')) {
            array_unshift($out, substr($word, 0, -1));
            if (strlen($word) > 4 && str_ends_with($word, 'es')) {
                array_unshift($out, substr($word, 0, -2));
                if (str_ends_with($word, 'ces')) {
                    array_unshift($out, substr($word, 0, -3).'z');
                }
            }
        }

        return $out;
    }

    /** Cómo suena, para «semento», «baldoza» o «balbula». */
    private static function sound(string $word): string
    {
        $word = (string) preg_replace(['/h/', '/[cs](?=[ei])|z/', '/qu(?=[ei])|c/', '/v/', '/ll/', '/g(?=[ei])/', '/(.)\1+/'], ['', 's', 'k', 'b', 'y', 'j', '$1'], $word);

        return (string) preg_replace('/s$/', '', $word);
    }

    /**
     * ¿La fila tiene todo lo que se pidió? Un número tiene que estar en la fila; una palabra también puede venir de su sección, y al menos
     * `$rowWords` tienen que ser de la fila.
     *
     * @param  list<string>  $wanted
     * @param  list<string>  $row
     * @param  list<string>  $section
     * @param  list<array<string, int>>  $likeness
     */
    private static function has(array $wanted, array $row, array $section, array $likeness, int $least, int $rowWords): bool
    {
        $own = $exact = 0;
        $used = [];
        foreach ($wanted as $k => $asked) {
            $number = SheetText::isNumber($asked);
            $best = 0;
            foreach ($row as $i => $piece) {
                $like = $likeness[$k][$piece] ?? 0;
                // En «4x4» hacen falta los dos cuatros.
                if ($like > $best && ! ($number && isset($used[$i]))) {
                    $best = $like;
                    $at = $i;
                }
            }
            if ($best >= $least) {
                $own++;
                $exact += $best === self::SAME ? 1 : 0;
                if ($number && isset($at)) {
                    $used[$at] = true;
                }

                continue;
            }
            $around = $number ? 0 : max([0, ...array_map(fn (string $piece): int => $likeness[$k][$piece] ?? 0, $section)]);
            if ($around < $least) {
                return false;
            }
        }

        // Una sola palabra abreviada no alcanza para decir que es esa.
        return $own >= $rowWords && ($least === self::SAME || $exact > 0);
    }

    /**
     * Pidió «con» y la fila dice «sin», o al revés.
     *
     * @param  list<string>  $asked
     * @param  list<string>  $row
     */
    private static function opposite(array $asked, array $row): bool
    {
        return (in_array('con', $asked, true) && in_array('sin', $row, true) && ! in_array('con', $row, true))
            || (in_array('sin', $asked, true) && in_array('con', $row, true) && ! in_array('sin', $row, true));
    }

    /**
     * Las iguales primero y después las que contienen, de la que menos palabras de más tiene a la que más. Una fila que puede ser un título de
     * sección solo sale si no hay otra.
     *
     * @param  list<int>  $equal
     * @param  array<int, int>  $contains  la fila y cuántas palabras tiene
     */
    private static function best(SheetTable $table, array $equal, array $contains, int $limit): ?SheetMatches
    {
        asort($contains);
        $all = [...$equal, ...array_keys($contains)];
        $sure = array_values(array_filter($all, fn (int $i): bool => ! $table->items[$i]['maybe']));
        $kept = $sure !== [] ? $sure : $all;
        if ($kept === []) {
            return null;
        }

        return new SheetMatches(in_array($kept[0], $equal, true) ? 'equal' : 'contains', array_slice($kept, 0, $limit), count($kept));
    }

    /**
     * @param  list<string>  $wanted
     * @param  array<int, list<string>>  $pieces
     * @param  array<string, true>  $words
     */
    private static function similar(SheetTable $table, array $wanted, array $pieces, array $words, int $limit): SheetMatches
    {
        if (count($wanted) === 1 && strlen($wanted[0]) < 4) {
            return new SheetMatches('none');   // «sal» no es «salsa»
        }
        $likeness = self::likenesses($wanted, array_map(strval(...), array_keys($words)));
        $found = [];
        foreach ($pieces as $i => $row) {
            $score = 0.0;
            $words = false;
            foreach ($wanted as $k => $asked) {
                $best = max([0, ...array_map(fn (string $piece): int => $likeness[$k][$piece] ?? 0, $row)]);
                $score += [0, 0, 0.7, 0.85, 1][$best];
                $words = $words || ($best > 0 && ! SheetText::isNumber($asked));
            }
            // Compartir solo un número no es parecerse.
            if ($words && $score / count($wanted) >= self::ENOUGH && ! $table->items[$i]['maybe']) {
                $found[$i] = $score;
            }
        }
        arsort($found);

        return $found === [] ? new SheetMatches('none') : new SheetMatches('similar', array_slice(array_keys($found), 0, $limit), count($found));
    }
}
