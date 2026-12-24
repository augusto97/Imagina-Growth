<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

/**
 * Un valor escrito como lo escribe cada programa y cada persona (0.92.0): «$1.250.000,00», «1,250,000.00», «1'250.000», «1.2M»,
 * «800 mil», «R$ 1.250,00» o «(1,250.00)». Devuelve el número con dos decimales, o null si no lo es.
 *
 * Un solo separador seguido de tres cifras es de miles («1.250» son mil doscientos cincuenta), salvo que la misma columna muestre que
 * con ese signo separa los decimales (`style`).
 */
final class Amounts
{
    /** Más que esto no es un precio: es un teléfono o un código en la columna equivocada. */
    public const MAX = 999_999_999_999;

    public static function parse(string $raw, ?string $decimal = null): ?string
    {
        $text = mb_strtolower(trim($raw));
        $negative = preg_match('/^\(.*\)$/', $text) === 1 || preg_match('/^[^\d]*-\s*[^\d]*\d/', $text) === 1;
        // Lo que rodea al número: el signo o el código de la moneda. Un «-» al final («1.250.000,-») no dice nada.
        if (str_contains($text, '%') || preg_match('/^[^\d]{0,12}?(\d[\d\s.,\'’´`]*)\s*(?:,-|\.-)?(?:\s*(millones|millón|millon|milhões|milhoes|milhão|milhao|mill|mil|mios|mio|mm|m|k|bn|b)(?!\p{L}))?\.?[^\d]{0,16}$/u', $text, $m) !== 1) {
            return null;
        }
        $suffix = $m[2] ?? '';
        $digits = rtrim($m[1], " .,'’´`");
        // «1'250.000»: con el apóstrofo de los millones, el punto es de miles.
        $grouped = preg_match('/[\'’´`]\d{3}[.,]\d{3}$/u', $digits) === 1;
        $digits = (string) preg_replace($grouped ? '/[^\d]+/u' : '/[\s\'’´`]+/u', '', $digits);
        $number = self::number($digits, $suffix !== '' ? '.' : $decimal, $suffix !== '');
        if ($number === null) {
            return null;
        }
        $number *= match (true) {
            $suffix === '' => 1,
            in_array($suffix, ['k', 'mil'], true) => 1_000,
            in_array($suffix, ['b', 'bn'], true) => 1_000_000_000,
            default => 1_000_000,
        };

        return number_format($negative ? -$number : $number, 2, '.', '');
    }

    /**
     * Con qué signo separa los decimales esta columna: «.» o «,»; null si no se sabe.
     *
     * @param  iterable<string>  $values
     */
    public static function style(iterable $values): ?string
    {
        $votes = ['.' => 0, ',' => 0];
        foreach ($values as $value) {
            $text = (string) preg_replace('/[^\d.,]+/', '', $value);
            if (preg_match('/^\d{1,3}(?:[.,]\d{3})+([.,])\d{1,2}$/', $text, $m) === 1 || preg_match('/^\d+([.,])(?:\d{1,2}|\d{4,})$/', $text, $m) === 1) {
                $votes[$m[1]]++;
            } elseif (preg_match('/^\d{1,3}(?:([.,])\d{3}){2,}$/', $text, $m) === 1) {
                $votes[$m[1] === '.' ? ',' : '.']++;
            }
        }

        return $votes['.'] === $votes[','] ? null : ($votes['.'] > $votes[','] ? '.' : ',');
    }

    private static function number(string $text, ?string $decimal, bool $short): ?float
    {
        $dots = substr_count($text, '.');
        $commas = substr_count($text, ',');
        if ($dots > 0 && $commas > 0) {
            // Con los dos signos, el último separa los decimales.
            $last = strrpos($text, '.') > strrpos($text, ',') ? '.' : ',';
            $text = str_replace($last === '.' ? ',' : '.', '', $text);
            $text = substr_count($text, $last) > 1 ? str_replace($last, '', $text) : str_replace($last, '.', $text);
        } elseif ($dots + $commas > 0) {
            $sign = $dots > 0 ? '.' : ',';
            $last = (int) strrpos($text, $sign);
            // Repetido y con otra cosa que tres cifras al final («1.250.00»): el último separa los decimales.
            $thousands = $dots + $commas > 1 ? strlen($text) - $last - 1 === 3 : preg_match('/^[1-9]\d{0,2}[.,]\d{3}$/', $text) === 1 && ! $short && $decimal !== $sign;
            $text = str_replace($sign, '', substr($text, 0, $last)).($thousands ? '' : '.').substr($text, $last + 1);
        }

        return is_numeric($text) ? (float) $text : null;
    }
}
