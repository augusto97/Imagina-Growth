<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Support;

use App\Domain\Intelligence\Ai\Data\NumberValidation;
use App\Support\Money\NumberStyle;

/**
 * «La IA no inventa números» (CLAUDE.md §3.6, inteligencia.md §6.1): toda cifra de
 * un texto generado debe existir en los hechos que se le pasaron, con tolerancia
 * por redondeo.
 *
 * - Lee cifras en el formato del país del negocio (0.78.0, `NumberStyle`): en Colombia y Venezuela, miles con punto
 *   (`1.232.100`) y decimales con coma (`2,1`); en México, `1,232,100` y `2.1`. Y dinero (`$185.000`), porcentajes
 *   (`18 %`), multiplicadores (`2,1×`) y escalas (`1,2 millones`, `37 mil`).
 * - No revisa enlaces, fechas («10 de noviembre», «del 3 al 9»), años sueltos, horas
 *   (`7:00`), viñetas al inicio de línea ni los enteros de
 *   `igr-ai.validator.free_integers` («3 acciones»). Tampoco lo que va pegado a
 *   letras (códigos de cupón como `PRIMA15`).
 * - Una cifra coincide con un hecho si, redondeado el hecho a la precisión con que
 *   se escribió la cifra, son iguales. Un porcentaje también coincide con una
 *   proporción (0,183 → 18,3 %). Los ceros finales cuentan como redondeo
 *   (`$185.000` cubre 185.432). El signo no cuenta: la dirección va en palabras.
 *
 * Esa tolerancia es solo para informes y análisis internos (`validate`). Lo que lee un cliente, y lo que el agente aprende
 * para decírselo, va con `exact` (0.75.0): un precio redondeado es un precio que no existe.
 */
final class NumberValidator
{
    public const MONTHS = 'enero|febrero|marzo|abril|mayo|junio|julio|agosto|septiembre|setiembre|octubre|noviembre|diciembre|ene|feb|mar|abr|may|jun|jul|ago|sep|oct|nov|dic';

    private const NUMBER = '/(?<![\p{L}\d_.,])(?:US)?\$?\s?(\d{1,3}(?:\.\d{3})+(?:,\d+)?|\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:[.,]\d+)?)(\s?(?:%|por\s?ciento|x|×|veces)|\s(?:mil\s+millones|millones|millón|mil|M)\b)?(?![\p{L}\d_])/u';

    /**
     * @param  array<mixed>  $facts
     */
    public function validate(string $text, array $facts): NumberValidation
    {
        $known = $this->factNumbers($facts);
        $free = array_map('floatval', (array) config('igr-ai.validator.free_integers', [1, 2, 3]));
        $clean = $this->stripIgnored($text);
        $checked = [];
        $unknown = [];
        if (preg_match_all(self::NUMBER, $clean, $matches, PREG_SET_ORDER) === false) {
            return new NumberValidation([], []);
        }
        foreach ($matches as $m) {
            $raw = trim($m[0]);
            [$value, $decimals] = self::parse($m[1]);
            $suffix = mb_strtolower(trim($m[2] ?? ''));
            $scale = match (true) {
                str_contains($suffix, 'mil millones') => 1_000_000_000,
                str_contains($suffix, 'millon') || str_contains($suffix, 'millón') || $suffix === 'm' => 1_000_000,
                $suffix === 'mil' => 1_000,
                default => 1,
            };
            $percent = str_contains($suffix, '%') || str_contains($suffix, 'ciento');
            if ($scale === 1 && ! $percent && $decimals === 0 && in_array($value, $free, true)) {
                continue;
            }
            $checked[] = $raw;
            if (! $this->matches($value, $decimals, $scale, $percent, $known)) {
                $unknown[] = $raw;
            }
        }

        return new NumberValidation($checked, array_values(array_unique($unknown)));
    }

    /**
     * Para lo que lee un cliente (0.75.0, `ExactFigures`): cada monto debe ser el del hecho (solo se perdonan los decimales
     * que no se escriben, nunca más del 1 %), un porcentaje solo se compara con porcentajes y una promoción («2x1») o un
     * monto en letras también necesita respaldo. Una cantidad («quedan 9 horas») no la respalda una hora ni una fecha.
     *
     * Con `$moneyFacts`, los montos y las promociones valen solo si están ahí: lo que propuso el cliente («¿me lo dejas en
     * 200?») respalda una cantidad, nunca un precio.
     *
     * @param  array<mixed>  $facts
     * @param  array<mixed>|null  $moneyFacts
     */
    public function exact(string $text, array $facts, ?array $moneyFacts = null): NumberValidation
    {
        $trusted = $moneyFacts === null ? null : ExactFigures::facts($moneyFacts);
        $known = ExactFigures::facts($facts);
        [$checked, $unknown] = $this->unbacked($text, $known);
        if ($trusted !== null && ($amounts = ExactFigures::amounts($text)) !== '') {
            $unknown = [...$unknown, ...$this->unbacked($amounts, $trusted)[1]];
        }
        foreach (ExactFigures::promos($text) as $promo => $raw) {
            $checked[] = $raw;
            if (! ExactFigures::backsPromo(($trusted ?? $known)['promos'], $promo)) {
                $unknown[] = $raw;
            }
        }

        return new NumberValidation($checked, array_values(array_unique($unknown)));
    }

    /**
     * @param  array{numbers: list<float>, counts: list<float>, percents: list<float>, promos: array<string, true>}  $known
     * @return array{0: list<string>, 1: list<string>} las cifras revisadas y las que no están
     */
    private function unbacked(string $text, array $known): array
    {
        $free = array_map('floatval', (array) config('igr-ai.validator.free_integers', [1, 2, 3]));
        $checked = [];
        $unknown = [];
        foreach (ExactFigures::figures($this->stripIgnored($text, true)) as $f) {
            if ($f['plain'] && ! $f['money'] && $f['decimals'] === 0 && in_array($f['values'][0], $free, true)) {
                continue;
            }
            $checked[] = $f['raw'];
            $half = 0.5 * 10 ** (-$f['decimals']);
            foreach ($f['values'] as $value) {
                foreach ($known[$f['percent'] ? 'percents' : (($f['count'] ?? false) ? 'counts' : 'numbers')] as $fact) {
                    // Un promedio de 4,65 se puede escribir «4,7»; un monto o un entero, casi exacto.
                    if (abs($fact - $value) <= ($f['money'] || $f['decimals'] === 0 ? min($half, 0.01 * $fact) : $half) + 1e-9) {
                        continue 3;
                    }
                }
            }
            $unknown[] = $f['raw'];
        }

        return [$checked, $unknown];
    }

    /**
     * Las lecturas de una cifra escrita en un hecho. En México, «1.250» es 1.25, pero también puede ser un millar que el
     * negocio copió con el otro formato: valen las dos.
     *
     * @return list<float>
     */
    public static function readings(string $s): array
    {
        $value = self::parse($s)[0];

        return NumberStyle::mexican() && preg_match('/^[1-9]\d{0,2}\.\d{3}$/', $s) === 1 ? [$value, (float) str_replace('.', '', $s)] : [$value];
    }

    /**
     * @return array{0: float, 1: int} valor y decimales con que se escribió
     */
    public static function parse(string $s): array
    {
        if (NumberStyle::mexican()) {
            if (preg_match('/^\d{1,3}(?:,\d{3})+(?:\.(\d+))?$/', $s, $m) === 1) {
                return [(float) str_replace(',', '', $s), strlen($m[1] ?? '')];
            }
            if (preg_match('/^\d+\.(\d+)$/', $s, $m) === 1) {
                return [(float) $s, strlen($m[1])];
            }
        }
        if (preg_match('/^\d{1,3}(\.\d{3})+(,\d+)?$/', $s) === 1) {
            [$int, $dec] = array_pad(explode(',', $s), 2, '');

            return [(float) (str_replace('.', '', $int).($dec !== '' ? '.'.$dec : '')), strlen($dec)];
        }
        if (str_contains($s, ',')) {
            [$int, $dec] = explode(',', $s, 2);

            return [(float) ($int.'.'.$dec), strlen($dec)];
        }
        if (str_contains($s, '.')) {
            [$int, $dec] = explode('.', $s, 2);
            // 2.500 con tres decimales es un millar escrito a la colombiana.
            if (strlen($dec) === 3) {
                return [(float) ($int.$dec), 0];
            }

            return [(float) $s, strlen($dec)];
        }

        return [(float) $s, 0];
    }

    /**
     * @param  list<float>  $known
     */
    private function matches(float $value, int $decimals, int $scale, bool $percent, array $known): bool
    {
        $shown = abs($value) * $scale;
        $tolerance = 0.5 * 10 ** (-$decimals) * $scale + 1e-9;
        if ($decimals === 0 && $scale === 1 && $shown >= 1000) {
            // $185.000 redondea a miles: cuenta los ceros finales.
            $zeros = strlen((string) (int) $shown) - strlen(rtrim((string) (int) $shown, '0'));
            $tolerance = max($tolerance, 0.5 * 10 ** min($zeros, 6));
        }
        foreach ($known as $fact) {
            $f = abs($fact);
            if (abs($f - $shown) <= $tolerance) {
                return true;
            }
            if ($percent && $f <= 1.5 && abs($f * 100 - $shown) <= $tolerance) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<mixed>  $facts
     * @return list<float>
     */
    private function factNumbers(array $facts): array
    {
        $out = [];
        array_walk_recursive($facts, function (mixed $v) use (&$out): void {
            if (is_int($v) || is_float($v)) {
                $out[] = (float) $v;
            } elseif (is_string($v) && is_numeric($v)) {
                $out[] = (float) $v;
            } elseif (is_string($v) && preg_match_all(self::NUMBER, $v, $m) > 0) {
                foreach ($m[1] as $n) {
                    array_push($out, ...self::readings($n));
                }
            }
        });

        return array_values(array_unique($out, SORT_REGULAR));
    }

    /** Quita lo que no es una cifra para validar: fechas, años, horas y viñetas. Con `$exact`, «2000 pesos» o «cuesta 2000» no es un año. */
    private function stripIgnored(string $text, bool $exact = false): string
    {
        $months = self::MONTHS;
        // Un enlace no es una cifra (el carrito, el pago o la tienda: http://127.0.0.1:8080/?igr_cart=…).
        $text = (string) preg_replace('#\bhttps?://\S+#iu', ' ', $text);
        $text = (string) preg_replace('/\b\d{1,2}(\s*(?:,|y|al|a|-|–)\s*\d{1,2})*\s+de\s+(?:'.$months.')\b/iu', ' ', $text);
        $text = (string) preg_replace('/\b(?:'.$months.')\.?\s+\d{1,2}\b/iu', ' ', $text);
        $text = (string) preg_replace('/\b\d{1,2}\/\d{1,2}(\/\d{2,4})?\b|\b\d{4}-\d{2}-\d{2}\b/u', ' ', $text);
        [$price, $currency] = $exact ? ['(?<!cuesta |cuestan |vale |valen |precio |precio: )', '(?!\s?(?:%|(?:pesos|d[oó]lares|bol[ií]vares|usd|cop|mxn|mil|millones)\b))'] : ['', ''];
        $text = (string) preg_replace('/(?<![\d.,$])'.$price.'\b(19|20)\d{2}\b(?![.,]\d)'.$currency.'/iu', ' ', $text);
        $text = (string) preg_replace('/\b\d{1,2}:\d{2}\b/u', ' ', $text);
        $text = (string) preg_replace('/^\s*\d+[.)]\s/mu', ' ', $text);

        return (string) preg_replace('/\bsemana\s+\d{1,2}\b/iu', ' ', $text);
    }
}
