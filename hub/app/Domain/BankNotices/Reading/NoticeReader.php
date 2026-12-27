<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Reading;

/**
 * Aprende dónde está cada dato de un aviso y lo busca en los siguientes (0.96.0, docs/diseno/correo-que-entra.md §5). No adivina: si algo no
 * es como en el que se enseñó, no lee nada y lo pregunta una persona. No usa IA.
 *
 * Lo aprendido son «formas» (`way`): qué hay antes y después de cada dato, y las líneas que dicen qué pasó con la plata. Hay dos por aviso
 * porque un correo de texto se parte en líneas según el largo del nombre (`NoticeText::of`); si las dos leen algo distinto, no vale ninguna.
 *
 * @phpstan-type Around array{before: list<string>, after: list<string>, need: int}
 * @phpstan-type Way array{join: bool, fields: array<string, Around>, lines: list<string>, subject: string}
 * @phpstan-type Fields array<string, array{0: int, 1: int}>
 */
final class NoticeReader
{
    public const FIELDS = ['amount', 'payer', 'time', 'reference'];

    /** Cuántas palabras puede tener cada dato. */
    private const LONGEST = ['payer' => 14, 'time' => 16, 'reference' => 6];

    /**
     * @param  Fields  $fields  de qué palabra a cuál está cada dato que alguien señaló
     * @return list<Way>
     */
    public static function learn(string $subject, string $text, array $fields): array
    {
        $ways = [];
        foreach ([true, false] as $join) {
            $notice = NoticeText::of($subject, $text, $join);
            $around = [];
            $known = [];
            foreach (self::FIELDS as $name) {
                if (! isset($fields[$name])) {
                    continue;
                }
                [$from, $to] = $fields[$name];
                // Para el valor se tapa el nombre, que cambia de largo; para los demás, lo que ya se habrá encontrado al leer.
                $seen = $name === 'amount' ? array_intersect_key($fields, ['payer' => true]) : $known;
                $before = $notice->before($from, $seen);
                $around[$name] = ['before' => $before, 'after' => $notice->after($to, $seen), 'need' => $name === 'amount' ? self::enough($notice, $from, $before) : count($before)];
                $known[$name] = $fields[$name];
            }
            $hidden = isset($fields['payer']) ? $notice->hiding($fields['payer']) : $notice;
            $ways[] = ['join' => $join, 'fields' => $around, 'lines' => $hidden->moneyLines($fields), 'subject' => $hidden->subject($fields)];
        }

        return $ways;
    }

    /**
     * @param  list<Way>  $ways
     * @param  array{thousands: string|null, decimal: string|null}|null  $style
     * @param  string  $own  la moneda del negocio
     */
    public static function read(array $ways, ?array $style, string $own, string $subject, string $text): ?NoticeRead
    {
        $found = [];
        foreach ($ways as $way) {
            $read = self::readWay($way, $style, $own, NoticeText::of($subject, $text, $way['join']));
            if ($read !== null) {
                $found[] = $read;
            }
        }
        foreach ($found as $read) {
            if ($read->amount !== $found[0]->amount || $read->currency !== $found[0]->currency || $read->payer !== $found[0]->payer) {
                return null;
            }
        }

        return $found[0] ?? null;
    }

    /**
     * ¿Es uno de los que alguien dijo que no son de plata que entra? Uno que solo se le parece no cuenta: esos no se guardan ni se preguntan.
     *
     * @param  Way  $way
     */
    public static function ignores(array $way, string $subject, string $text): bool
    {
        $notice = NoticeText::of($subject, $text, $way['join']);
        if ($notice->subject() !== $way['subject'] && similar_text($notice->subject(), $way['subject'], $same) >= 0 && $same < 80) {
            return false;
        }
        $lines = $notice->moneyLines();
        $roots = fn (array $lines): array => array_values(array_unique(array_merge([], ...array_map(MoneyWords::roots(...), $lines))));
        [$here, $there] = [$roots($lines), $roots($way['lines'])];
        sort($here);
        sort($there);
        if ($here !== $there) {
            return false;
        }

        // Sin una palabra de que salió plata, solo el mismo aviso letra por letra.
        return array_filter($way['lines'], MoneyWords::doubts(...)) !== [] || $lines === $way['lines'];
    }

    /** @return list<Way> */
    public static function learnToIgnore(string $subject, string $text): array
    {
        $notice = NoticeText::of($subject, $text, false);

        return [['join' => false, 'fields' => [], 'lines' => $notice->moneyLines(), 'subject' => $notice->subject()]];
    }

    /**
     * Junta dos formas del mismo aviso que solo se distinguen en algo que nadie señaló («Recibiste una transferencia de ANA GÓMEZ»): esa parte
     * queda como «lo que sea», y nunca con una palabra que diga qué pasó con la plata.
     *
     * @param  list<Way>  $old
     * @param  list<Way>  $new
     * @return list<Way>|null null si son avisos distintos
     */
    public static function merge(array $old, array $new): ?array
    {
        if (count($old) !== count($new)) {
            return null;
        }
        $out = [];
        foreach ($new as $i => $way) {
            $lines = [];
            if ($old[$i]['join'] !== $way['join'] || count($old[$i]['lines']) !== count($way['lines']) || $old[$i]['fields'] !== $way['fields']) {
                return null;
            }
            foreach ($way['lines'] as $n => $line) {
                $line = $line === $old[$i]['lines'][$n] ? $line : self::common($old[$i]['lines'][$n], $line);
                if ($line === null) {
                    return null;
                }
                $lines[] = $line;
            }
            $out[] = ['lines' => $lines] + $way;
        }

        return $out;
    }

    private static function common(string $a, string $b): ?string
    {
        [$x, $y] = [explode(' ', $a), explode(' ', $b)];
        $start = [];
        while ($x !== [] && $y !== [] && $x[0] === $y[0]) {
            $start[] = array_shift($x);
            array_shift($y);
        }
        $end = [];
        while ($x !== [] && $y !== [] && $x[count($x) - 1] === $y[count($y) - 1]) {
            array_unshift($end, array_pop($x));
            array_pop($y);
        }

        return count($start) + count($end) >= 2 && MoneyWords::roots(implode(' ', [...$x, '|', ...$y])) === [] ? implode(' ', [...$start, '*', ...$end]) : null;
    }

    /**
     * @param  Way  $way
     * @param  array{thousands: string|null, decimal: string|null}|null  $style
     */
    private static function readWay(array $way, ?array $style, string $own, NoticeText $notice): ?NoticeRead
    {
        $amount = isset($way['fields']['amount']) ? self::amount($way['fields']['amount'], $style, $own, $notice) : null;
        if ($amount === null) {
            return null;
        }
        $fields = ['amount' => [$amount['at'], $amount['at']]];
        $said = [];
        foreach (['payer', 'time', 'reference'] as $name) {
            $place = isset($way['fields'][$name]) ? self::place($notice, $way['fields'][$name], $fields, $name) : null;
            if ($place !== null) {
                $fields[$name] = $place;
                $said[$name] = trim($notice->raw(...$place), " \t.,;:-");
            }
        }
        $hidden = isset($fields['payer']) ? $notice->hiding($fields['payer']) : $notice;
        $lines = $hidden->moneyLines($fields);
        if ($way['lines'] === [] ? $hidden->subject($fields) !== $way['subject'] : ($lines === [] || array_filter($lines, fn (string $l): bool => ! self::allowed($l, $way['lines'])) !== [])) {
            return null;
        }

        return new NoticeRead($amount['value'], $amount['currency'], $said['payer'] ?? null, $said['time'] ?? null, $said['reference'] ?? null);
    }

    /** @param list<string> $lines */
    private static function allowed(string $line, array $lines): bool
    {
        foreach ($lines as $known) {
            if ($line === $known) {
                return true;
            }
            if (str_contains($known, '*') && preg_match('/^'.str_replace('\*', '(.{0,120}?)', preg_quote($known, '/')).'$/u', $line, $m) === 1 && MoneyWords::roots($m[1] ?? '') === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * El valor: el que tiene lo mismo antes. Si hay varios distintos, el que se parece más; si sigue la duda, ninguno.
     *
     * @param  Around  $around
     * @param  array{thousands: string|null, decimal: string|null}|null  $style
     * @return array{at: int, value: string, currency: string}|null
     */
    private static function amount(array $around, ?array $style, string $own, NoticeText $notice): ?array
    {
        $found = [];
        foreach ($notice->amounts() as $at) {
            $before = $notice->before($at);
            if (array_slice($before, 0, $around['need']) !== array_slice($around['before'], 0, $around['need'])) {
                continue;
            }
            $readings = NoticeAmount::readings($notice->tokens[$at]->text, $style);
            $currency = NoticeAmount::currency($notice->currencies($at), $own);
            $found[] = ['at' => $at, 'value' => count($readings) === 1 ? $readings[0]->value : null, 'currency' => $currency, 'before' => $before, 'after' => $notice->after($at)];
        }
        $distinct = fn (array $list): int => count(array_unique(array_map(fn (array $f): string => $f['value'].$f['currency'], $list)));
        for ($n = $around['need'] + 1; $distinct($found) > 1 && $n <= count($around['before']); $n++) {
            $closer = array_values(array_filter($found, fn (array $f): bool => array_slice($f['before'], 0, $n) === array_slice($around['before'], 0, $n)));
            $found = $closer === [] ? $found : $closer;
        }
        for ($n = 1; $distinct($found) > 1 && $n <= count($around['after']); $n++) {
            $closer = array_values(array_filter($found, fn (array $f): bool => array_slice($f['after'], 0, $n) === array_slice($around['after'], 0, $n)));
            $found = $closer === [] ? $found : $closer;
        }

        return $found !== [] && $distinct($found) === 1 && $found[0]['value'] !== null && $found[0]['currency'] !== null
            ? ['at' => $found[0]['at'], 'value' => $found[0]['value'], 'currency' => $found[0]['currency']] : null;
    }

    /**
     * Un dato de largo variable: lo que hay entre lo de antes y lo de después.
     *
     * @param  Around  $around
     * @param  Fields  $known
     * @return array{0: int, 1: int}|null
     */
    private static function place(NoticeText $notice, array $around, array $known, string $name): ?array
    {
        $found = [];
        $taken = fn (int $i): bool => array_filter($known, fn (array $f): bool => $i >= $f[0] && $i <= $f[1]) !== [];
        foreach ($notice->tokens as $from => $token) {
            if ($token->type === NoticeToken::MARK || $taken($from) || $notice->continuesNumber($from) || $notice->before($from, $known) !== $around['before']) {
                continue;
            }
            for ($to = $from; $to < $from + self::LONGEST[$name] && $notice->line($to) === $token->line && ! $taken($to); $to++) {
                $after = $notice->after($to, $known + [$name => [$from, $to]]);
                if (array_slice($after, 0, count($around['after'])) === $around['after']) {
                    if ($name !== 'payer' || self::isName($notice, $from, $to)) {
                        $found[mb_strtolower($notice->raw($from, $to))] = [$from, $to];
                    }
                    break;
                }
            }
        }

        return count($found) === 1 ? array_values($found)[0] : null;
    }

    private static function isName(NoticeText $notice, int $from, int $to): bool
    {
        $words = 0;
        for ($i = $from; $i <= $to; $i++) {
            $words += $notice->tokens[$i]->type === NoticeToken::WORD && mb_strlen($notice->tokens[$i]->text) >= 2 ? 1 : 0;
        }

        return $words > 0;
    }

    /**
     * Cuánto de lo de antes hace falta para no confundir el valor con otro número del mismo aviso: al menos una palabra.
     *
     * @param  list<string>  $before
     */
    private static function enough(NoticeText $notice, int $at, array $before): int
    {
        $others = array_map(fn (int $i): array => $notice->before($i), array_filter($notice->amounts(), fn (int $i): bool => $i !== $at && $notice->tokens[$i]->text !== $notice->tokens[$at]->text));
        for ($n = 1; $n < count($before); $n++) {
            $here = array_slice($before, 0, $n);
            if (array_filter($here, fn (string $i): bool => preg_match('/^\p{L}/u', $i) === 1) !== [] && array_filter($others, fn (array $o): bool => array_slice($o, 0, $n) === $here) === []) {
                return $n;
            }
        }

        return count($before);
    }
}
