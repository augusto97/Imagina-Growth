<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Close;

use Illuminate\Support\Str;

/**
 * El valor que hay en lo que dijo alguien («2 palos», «millón y medio», «350 mil»), convertido por código (0.92.0,
 * docs/diseno/venta-en-el-chat.md §3): la IA no escribe precios. Solo cuando es **una** cifra clara. Con un rango («entre 2 y 3 palos»),
 * dos cifras, otra moneda, un valor por mes o por unidad, o un número suelto que no se sabe si son miles («200»), devuelve null: se
 * muestra la frase y el valor lo escribe la persona.
 */
final class SaidMoney
{
    private const MILLIONS = 'millones|millon|milloncitos?|mdp|palos?|palitos?';

    private const THOUSANDS = 'mil|miles|k|lucas?|luquitas?|lukas?';

    /** De ahí para abajo, un número suelto puede ser miles o millones. */
    private const BARE_MIN = ['COP' => 10000, 'PYG' => 10000, 'CLP' => 1000, 'ARS' => 1000, 'CRC' => 1000, 'MXN' => 100, 'VES' => 100];

    /** Un valor por periodo, por unidad, o que solo dice desde dónde: no es lo que vale la venta. */
    private const NOT_A_TOTAL = '/\b(mensual(es)?|semanal(es)?|quincenal(es)?|diari[oa]s?|anual(es)?|al mes|al ano|al dia|por mes|por ano|por dia|por persona|por unidad|cada un[oa]|cada mes|c u|la hora|por hora|cuotas?|mas de|minimo|desde|a partir de|menos de)\b/';

    private const UNITS = ['un' => 1, 'uno' => 1, 'una' => 1, 'dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5, 'seis' => 6, 'siete' => 7, 'ocho' => 8, 'nueve' => 9, 'diez' => 10,
        'once' => 11, 'doce' => 12, 'trece' => 13, 'catorce' => 14, 'quince' => 15, 'veinte' => 20, 'veinticinco' => 25, 'treinta' => 30, 'cuarenta' => 40, 'cincuenta' => 50, 'sesenta' => 60,
        'setenta' => 70, 'ochenta' => 80, 'noventa' => 90, 'cien' => 100, 'ciento' => 100, 'doscientos' => 200, 'trescientos' => 300, 'cuatrocientos' => 400, 'quinientos' => 500,
        'seiscientos' => 600, 'setecientos' => 700, 'ochocientos' => 800, 'novecientos' => 900];

    /**
     * @param  string  $said  lo que se leyó («3 palos»)
     * @param  string|null  $quote  la frase de donde salió: si ahí es parte de un rango, no vale
     * @return string|null el valor con dos decimales
     */
    public static function amount(string $said, ?string $quote, string $currency): ?string
    {
        $said = self::plain($said);
        $context = $quote !== null && trim($quote) !== '' ? self::plain($quote) : $said;
        if (preg_match(self::NOT_A_TOTAL, $said.' '.$context) === 1 || self::otherCurrency($said.' '.$context, strtoupper($currency))) {
            return null;
        }
        if (self::range($said) || self::range($context)) {
            return null;
        }
        $amounts = self::amounts($said, strtoupper($currency));

        return count($amounts) === 1 && $amounts[0] > 0 && $amounts[0] < 1e12 ? number_format($amounts[0], 2, '.', '') : null;
    }

    /** El rango completo, con sus palabras, si lo que se leyó es solo una parte («3 palos» de «tengo entre 2 y 3 palos»); si no, null. */
    public static function wholeRange(string $said, string $quote): ?string
    {
        if (self::range(self::plain($said)) || ! self::range(self::plain($quote))) {
            return null;
        }
        $number = '\$?\s?\d+(?:[.,]\d+)*(?:\s?(?:'.self::MILLIONS.'|'.self::THOUSANDS.'|millón)\b)?';

        return preg_match('/(?:\bentre\s+(?:los\s+|unos\s+)?)?'.$number.'\s*(?:-|\b(?:a|o|u|y|hasta)\b)\s*(?:los\s+|unos\s+)?'.$number.'/iu', $quote, $m) === 1 ? trim($m[0]) : trim($quote);
    }

    /** Minúsculas, sin tildes, con los números escritos en cifras y un espacio entre palabras. */
    private static function plain(string $text): string
    {
        $t = Str::lower(Str::ascii($text));
        $t = (string) preg_replace('/(\d)\s*(k|mil|millon(?:es)?|palos?|lucas?)\b/', '$1 $2', $t);
        $t = (string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9$.,%\/ -]+/', ' ', $t));
        $t = ' '.trim($t).' ';
        // «medio millón», «un millón y medio», «dos y medio».
        $t = (string) preg_replace('/\bmedi[oa] (millon|palo)\b/', '0,5 $1', $t);
        $words = implode('|', array_keys(self::UNITS));
        $t = (string) preg_replace_callback('/\b(?:'.$words.')(?: (?:y )?(?:'.$words.'))*\b/', function (array $m): string {
            $sum = 0;
            $last = PHP_INT_MAX;
            foreach (preg_split('/ (?:y )?/', $m[0]) ?: [] as $word) {
                $n = self::UNITS[$word] ?? 0;
                if ($n >= $last || ($last < 20)) {
                    return $m[0]; // «dos tres»: no es un número
                }
                $sum += $n;
                $last = $n;
            }

            return (string) $sum;
        }, $t);
        $t = (string) preg_replace_callback('/\b(\d+) y medi[oa] ('.self::MILLIONS.'|'.self::THOUSANDS.')\b/', fn (array $m): string => $m[1].',5 '.$m[2], $t);
        $t = (string) preg_replace_callback('/\b(?:(\d+) )?(millon|millones|palo|palos) y medi[oa]\b/', fn (array $m): string => ($m[1] !== '' ? $m[1] : '1').',5 '.$m[2], $t);

        // «millón», sin número: uno.
        return (string) preg_replace('/(?<![0-9] )\b(millon|palo)\b/', '1 $1', $t);
    }

    /** Dos números unidos por «a», «o», «y» o un guion, o «entre … y …»: un rango. «2 millones y 500 mil» no lo es. */
    private static function range(string $t): bool
    {
        $number = '\$?\s?\d+(?:[.,]\d+)*';
        $scale = '(?: (?:'.self::MILLIONS.'|'.self::THOUSANDS.'))?';
        if (preg_match('/\bentre (?:los |unos )?'.$number.$scale.' (?:y|a|o) (?:los |unos )?'.$number.'/', $t) === 1) {
            return true;
        }
        if (preg_match_all('/('.$number.')('.$scale.') ?(?:-|\b(a|o|u|y|hasta)\b) ?(?:los |unos |maximo )?('.$number.')('.$scale.')/', $t, $all, PREG_SET_ORDER) < 1) {
            return false;
        }
        foreach ($all as $m) {
            $first = trim($m[2]);
            $second = trim($m[5] ?? '');
            $compound = in_array($m[3], ['y', ''], true) && preg_match('/^(?:'.self::MILLIONS.')$/', $first) === 1 && preg_match('/^(?:'.self::THOUSANDS.')$/', $second) === 1;
            if (! $compound && ($first !== '' || $second !== '' || strlen((string) preg_replace('/\D/', '', $m[4])) >= 4)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<float> */
    private static function amounts(string $t, string $currency): array
    {
        preg_match_all('/(?<![0-9.,])(\$ ?)?(\d+(?:[.,]\d+)*)(?: ('.self::MILLIONS.'|'.self::THOUSANDS.')\b)?(?= ?(%|[a-z\/]+)?)/', $t, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $out = [];
        $lastMillions = null;
        foreach ($found as $m) {
            $scale = ($m[3][0] ?? '') !== '' && $m[3][1] >= 0 ? (string) $m[3][0] : '';
            $number = self::number((string) $m[2][0], $scale !== '');
            if ($number === null) {
                return []; // un número que se puede leer de dos formas
            }
            $isMillions = $scale !== '' && preg_match('/^(?:'.self::MILLIONS.')$/', $scale) === 1;
            if ($scale === '') {
                $next = (string) ($m[4][0] ?? '');
                $marked = ($m[1][0] ?? '') !== '' || preg_match('/^(pesos|cop|mxn|usd|dolares|bolivares|bs|euros|soles|quetzales|colones|lempiras|cordobas|guaranies)$/', $next) === 1;
                if ($next === '%' || (! $marked && $next !== '' && preg_match('/^(para|por|en|de|del|maximo|max|mas|aprox|aproximadamente|total|libres?|y|e|o|pero|creo|digamos|nada)$/', $next) !== 1)) {
                    continue; // «3 cuartos», «10%»: no es dinero
                }
                if ($number < (self::BARE_MIN[$currency] ?? 1)) {
                    return [];
                }
                $out[] = $number;
                $lastMillions = null;

                continue;
            }
            $value = $number * ($isMillions ? 1e6 : 1e3);
            // «2 millones 500 mil»: es una sola cifra.
            if (! $isMillions && $lastMillions !== null && $value < 1e6) {
                $out[$lastMillions] += $value;
                $lastMillions = null;

                continue;
            }
            $out[] = $value;
            $lastMillions = $isMillions && fmod($number, 1.0) === 0.0 ? count($out) - 1 : null;
        }

        return array_values($out);
    }

    /** «1.200.000», «1,200,000.50», «2,5». Null si se puede leer de dos formas. */
    private static function number(string $raw, bool $scaled): ?float
    {
        if (preg_match('/^\d+$/', $raw) === 1) {
            return (float) $raw;
        }
        if (preg_match('/^\d+[.,]\d{1,2}$/', $raw) === 1) {
            return (float) str_replace(',', '.', $raw);
        }
        if ($scaled) {
            return null; // «1.250 millones»: ¿mil doscientos cincuenta o uno y cuarto?
        }
        if (preg_match('/^\d{1,3}(?:\.\d{3})+(?:,\d{1,2})?$/', $raw) === 1) {
            return (float) str_replace(['.', ','], ['', '.'], $raw);
        }
        if (preg_match('/^\d{1,3}(?:,\d{3})+(?:\.\d{1,2})?$/', $raw) === 1) {
            return (float) str_replace(',', '', $raw);
        }

        return null;
    }

    private static function otherCurrency(string $t, string $currency): bool
    {
        $named = [
            'USD' => '/\b(dolares?|usd|us|dolar)\b/', 'EUR' => '/\b(euros?|eur)\b/', 'VES' => '/\b(bolivares|bolos|bs)\b/', 'PEN' => '/\b(soles)\b/', 'GTQ' => '/\b(quetzales)\b/',
            'CRC' => '/\b(colones)\b/', 'HNL' => '/\b(lempiras)\b/', 'NIO' => '/\b(cordobas)\b/', 'PYG' => '/\b(guaranies)\b/',
        ];
        foreach ($named as $code => $pattern) {
            if ($code !== $currency && preg_match($pattern, $t) === 1) {
                return true;
            }
        }
        $pesos = ['COP' => 'cop', 'MXN' => 'mxn', 'CLP' => 'clp', 'ARS' => 'ars', 'DOP' => 'dop', 'UYU' => 'uyu'];
        if (preg_match('/\bpesos?\b/', $t) === 1 && ! isset($pesos[$currency])) {
            return true;
        }
        foreach ($pesos as $code => $word) {
            if ($code !== $currency && preg_match('/\b'.$word.'\b/', $t) === 1) {
                return true;
            }
        }

        return false;
    }
}
