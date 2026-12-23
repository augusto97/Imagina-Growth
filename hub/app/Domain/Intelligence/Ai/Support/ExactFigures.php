<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Support;

/**
 * Las cifras y promesas de un texto que lee un cliente (0.75.0), para compararlas **exactas** con los hechos
 * (`NumberValidator::exact`). Con la tolerancia de los informes, «$200.000» valía para un producto de $239.000.
 *
 * Además de las cifras escritas con números, lee los montos en letras o abreviados («ochenta mil pesos», «80 mil», «80k»,
 * «80 lucas»), los porcentajes (también «cien por ciento» y «mitad de precio») y las promociones «2x1», «dos por uno» y
 * «lleva 3 y paga 2». No son cifras: las medidas («una valla de 3x2 m»), la resolución («4K»), «mil gracias» ni «100 % algodón».
 */
final class ExactFigures
{
    private const NUMBER = '/(?<![\p{L}\d_.,])((?:US)?\$)?\s?(\d{1,3}(?:\.\d{3})+(?:,\d+)?|\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:[.,]\d+)?)'
        .'(\s?(?:%|por\s?ciento\b|k\b|lucas?\b|(?:x|×|veces)(?![\p{L}\d]))|\s(?:mil\s+millones|millones|mill[oó]n|mil|(?-i:M))\b)?(?![\p{L}\d_])/iu';

    private const CURRENCY = 'pesos|d[oó]lares|bol[ií]vares|usd|cop|mxn|lucas';

    /** Palabras que hacen de «2x1» una promoción y no una medida. */
    private const PROMO_WORDS = '/\b(?:promo\w*|oferta\w*|descuento\w*|llev\w+|paga\w*|pague\w*|gratis|combo\w*)\b/iu';

    /** Una frase que habla de dinero, también sin el signo («250 pesos», «descuento del 10 %»). */
    private const MONEY_SENTENCE = '/(?:\$|US\$|COP|MXN|USD)\s?\d|\d\s?(?:pesos|d[oó]lares|bol[ií]vares|usd|cop|mxn)\b|\b(?:precio|precios|cuesta|cuestan|costo|valor|vale|valen|descuento|oferta|cobro|cobramos)\b|\b(?:dej|qued|sal|pag)\w+\s+(?:en|a|por)\s+\d/iu';

    /** Los montos de una frase de dinero: con signo o moneda, porcentajes y escalas, o una cifra suelta antes del final. */
    private const MONEY_FIGURE = '/(?:US\$|\$|COP|MXN|USD)\s?\d(?:[\d.,]*\d)?(?:\s(?:mil\s+millones|millones|millón|mil|M)\b)?|\d(?:[\d.,]*\d)?\s?(?:%|por\s?ciento\b|(?:mil\s+millones|millones|millón|mil)\b|(?:pesos|d[oó]lares|bol[ií]vares|usd|cop|mxn)\b)|(?<![\p{L}\d_.,])\d(?:[\d.,]*\d)?(?=\s*(?:[.,;:!?)]\s|[.,;:!?)]?$))/iu';

    private const LENGTH_UNITS = '(?:mm|cms?|mts?|m²|m2|m|metros?|cent[ií]metros?|mil[ií]metros?|pulgadas?|pies|ft|in|")(?![\p{L}\d])';

    /** Cantidades de algo («quedan 9 horas», «vence en 21 días»): una hora o una fecha de los hechos no las respalda (0.84.0). */
    private const COUNTED = '(?:(?<hours>horas?|hrs?)|minutos?|d[ií]as?|semanas?|mes(?:es)?|a[ñn]os?|sesi[oó]n(?:es)?|clases?|citas?|cupos?|turnos?|puestos?|lugares|unidad(?:es)?|disponibles?|piezas?|pares?|cajas?|paquetes?|personas?|puntos?|cuotas?|pedidos?|compras?)';

    /** Las horas y las fechas de un hecho: «9:00 a. m.», «2027-03-21T15:00», «21/03/2027», «21 de marzo». */
    private const CLOCK = '/\b\d{4}-\d{2}-\d{2}(?:[T\s]\d{2}:\d{2}(?::\d{2})?(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?)?|\b\d{1,2}:\d{2}(?::\d{2})?\b|\b\d{1,2}\/\d{1,2}\/\d{2,4}\b|\b\d{1,2}\s?[ap]\.?\s?m\b'
        .'|\b\d{1,2}\s+de\s+(?:'.NumberValidator::MONTHS.')\b(?:\s+del?\s+\d{4}\b)?/iu';

    private const WORDS = [
        'un' => 1, 'uno' => 1, 'una' => 1, 'dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5, 'seis' => 6, 'siete' => 7, 'ocho' => 8, 'nueve' => 9, 'diez' => 10,
        'once' => 11, 'doce' => 12, 'trece' => 13, 'catorce' => 14, 'quince' => 15, 'dieciseis' => 16, 'diecisiete' => 17, 'dieciocho' => 18, 'diecinueve' => 19,
        'veinte' => 20, 'veintiun' => 21, 'veintiuno' => 21, 'veintiuna' => 21, 'veintidos' => 22, 'veintitres' => 23, 'veinticuatro' => 24, 'veinticinco' => 25,
        'veintiseis' => 26, 'veintisiete' => 27, 'veintiocho' => 28, 'veintinueve' => 29, 'treinta' => 30, 'cuarenta' => 40, 'cincuenta' => 50, 'sesenta' => 60,
        'setenta' => 70, 'ochenta' => 80, 'noventa' => 90, 'cien' => 100, 'ciento' => 100, 'doscientos' => 200, 'doscientas' => 200, 'trescientos' => 300, 'trescientas' => 300,
        'cuatrocientos' => 400, 'cuatrocientas' => 400, 'quinientos' => 500, 'quinientas' => 500, 'seiscientos' => 600, 'seiscientas' => 600, 'setecientos' => 700,
        'setecientas' => 700, 'ochocientos' => 800, 'ochocientas' => 800, 'novecientos' => 900, 'novecientas' => 900,
    ];

    /** Claves de un hecho numérico que es un porcentaje. */
    private const PERCENT_KEY = '/pct|percent|porcentaje|(?:^|_)(?:rate|ratio|tasa)(?:_|$)/i';

    /**
     * Las cifras del texto. Con `$isFact`, el texto es un dato del negocio: se lee todo, sin excepciones.
     *
     * @return list<array{raw: string, values: list<float>, decimals: int, percent: bool, money: bool, plain: bool, count?: bool}>
     */
    public static function figures(string $text, bool $isFact = false): array
    {
        $text = (string) preg_replace('#\bhttps?://\S+#iu', ' ', $text);
        if (! $isFact) {
            // «TV 4K» es una resolución, no cuatro mil («te lo dejo en 4K» sí es un monto).
            $text = (string) preg_replace('/(?<!\ben )(?<!\ba )(?<!\bpor )(?<![\d$.,])\b[248]K\b/u', ' ', $text);
        }
        [$out, $text] = self::wordAmounts($text);
        if (preg_match_all(self::NUMBER, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            return $out;
        }
        foreach ($matches as $m) {
            $suffix = mb_strtolower(trim((string) ($m[3][0] ?? '')));
            [$value, $decimals] = NumberValidator::parse($m[2][0]);
            $values = [$value];
            if ($isFact) {
                $values = NumberValidator::readings($m[2][0]);
            }
            // «1,299» es mil doscientos noventa y nueve en México y 1,299 con decimales en Colombia: valen las dos lecturas.
            if (preg_match('/^\d{1,3}(?:,\d{3})+(\.\d+)?$/', $m[2][0], $d) === 1) {
                $values[] = (float) str_replace(',', '', $m[2][0]);
                $decimals = isset($d[1]) ? strlen($d[1]) - 1 : 0;
            }
            $scale = match (true) {
                str_contains($suffix, 'mil millones') => 1_000_000_000,
                str_starts_with($suffix, 'mill') || $suffix === 'm' => 1_000_000,
                $suffix === 'mil' || $suffix === 'k' || str_starts_with($suffix, 'luca') => 1_000,
                default => 1,
            };
            $percent = str_contains($suffix, '%') || str_contains($suffix, 'ciento');
            $after = substr($text, $m[0][1] + strlen($m[0][0]), 40);
            if ($percent && ! $isFact && $value === 100.0 && self::isFigureOfSpeech($after)) {
                continue;
            }
            $scaled = array_map(fn (float $v): float => $v * $scale, $values);
            if ($isFact && $suffix === 'm') {
                $scaled[] = $value; // «Talla 10 M» en una ficha también es un 10
            }
            $currency = $m[1][0] !== '' || $scale > 1 || preg_match('/^\s?(?:'.self::CURRENCY.')\b/iu', $after) === 1;
            $plain = $scale === 1 && ! $percent;
            // «A las 18 horas» y «de 9 a 18 horas» son un horario; «quedan 9 horas», una cantidad.
            $count = $plain && ! $currency && $decimals === 0 && preg_match('/^\s+'.self::COUNTED.'\b/iu', $after, $noun) === 1
                && (($noun['hours'] ?? '') === '' || preg_match('/(?:\b(?:a|y|las|hasta)\s+|[-–]\s?)$/iu', substr($text, max(0, $m[0][1] - 10), min(10, $m[0][1]))) !== 1);
            $out[] = ['raw' => trim($m[0][0]), 'values' => $scaled, 'decimals' => $scale > 1 ? 0 : $decimals, 'percent' => $percent, 'money' => $currency && ! $percent, 'plain' => $plain, 'count' => $count];
            // «entre 10 y 20 %», «10-20 %»: en un dato, los dos son porcentajes.
            if ($isFact && $percent && preg_match('/(\d+(?:[.,]\d+)?)\s*%?\s*(?:-|–|a|al|y|o)\s*$/iu', substr($text, max(0, $m[0][1] - 12), min(12, $m[0][1])), $range) === 1) {
                $out[] = ['raw' => $range[1].' %', 'values' => [NumberValidator::parse($range[1])[0]], 'decimals' => 0, 'percent' => true, 'money' => false, 'plain' => false];
            }
        }
        // «A mitad de precio» promete el 50 %.
        if (preg_match_all('/\bmitad\s+del?\s+(?:precio|valor|costo)\b/iu', $text, $half) > 0 && ($isFact || ! self::refuses($text, $half[0][0]))) {
            $out[] = ['raw' => $half[0][0], 'values' => [50.0], 'decimals' => 0, 'percent' => true, 'money' => false, 'plain' => false];
        }

        return $out;
    }

    /**
     * Los montos de las frases (o líneas) que hablan de dinero, uno por línea; vacío si ninguno. Un regateo del cliente no
     * los respalda (`NumberValidator::exact`, 0.42.0).
     */
    public static function amounts(string $text): string
    {
        $out = [];
        foreach (preg_split('/(?<=[.!?])\s+|\n+/u', $text) ?: [] as $sentence) {
            if (preg_match(self::MONEY_SENTENCE, $sentence) === 1 && preg_match_all(self::MONEY_FIGURE, $sentence, $m) > 0) {
                array_push($out, ...$m[0]);
            }
            // Los montos en letras o abreviados («doscientos pesos», «80k») son dinero por sí solos.
            foreach (self::figures($sentence) as $figure) {
                if ($figure['money']) {
                    $out[] = $figure['raw'];
                }
            }
        }

        return implode("\n", array_unique(array_map('trim', $out)));
    }

    /**
     * Las promociones «NxM» del texto (`2x1`), escritas como sea. Una medida no cuenta y una negativa («no manejamos 2x1»),
     * tampoco. Con `$isFact`, todas; una medida con su unidad queda como `3x2m` y solo respalda lo que puede ser una medida
     * (`backsPromo`).
     *
     * @return array<string, string> `2x1` (o `2x1?` si podría ser una medida) → como se escribió
     */
    public static function promos(string $text, bool $isFact = false): array
    {
        $out = [];
        $found = function (string $raw, string $a, string $b, string $doubt = '') use (&$out, $text, $isFact): void {
            if ($isFact || ((int) $a > (int) $b && ! self::refuses($text, $raw))) {
                $out[$a.'x'.$b.$doubt] = trim($raw);
            }
        };
        preg_match_all('/(?<![\p{L}\d.,x×])(\d)\s?(?:[x×]|por)\s?(\d)(?![\d.,]*\d|\s?[x×]\s?\d)(\s?'.self::LENGTH_UNITS.')?/iu', $text, $m, PREG_SET_ORDER);
        foreach ($m as $hit) {
            $measure = ($hit[3] ?? '') !== '';
            if ($isFact) {
                $out[$hit[1].'x'.$hit[2].($measure ? 'm' : '')] = trim($hit[0]);
            } elseif (! $measure) {
                $found($hit[0], $hit[1], $hit[2], self::inPromoSentence($text, $hit[0]) ? '' : '?');
            }
        }
        preg_match_all('/\b(dos|tres|cuatro|cinco)\s+por\s+(uno|dos|tres|cuatro)\b/iu', $text, $m, PREG_SET_ORDER);
        foreach ($m as $hit) {
            $found($hit[0], (string) self::WORDS[mb_strtolower($hit[1])], (string) self::WORDS[mb_strtolower($hit[2])]);
        }
        $n = '(\d|uno|una|dos|tres|cuatro|cinco)';
        $digit = fn (string $w): string => ctype_digit($w) ? $w : (string) self::WORDS[mb_strtolower($w)];
        preg_match_all('/\bll[eé]v\w+\s+'.$n.'\b[^.!?\n]{0,20}\bpag\w+\s+(?:solo\s+)?'.$n.'\b/iu', $text, $m, PREG_SET_ORDER);
        foreach ($m as $hit) {
            $found($hit[0], $digit($hit[1]), $digit($hit[2]));
        }
        preg_match_all('/\bpag\w+\s+(?:solo\s+)?'.$n.'\b[^.!?\n]{0,20}\bll[eé]v\w+\s+'.$n.'\b/iu', $text, $m, PREG_SET_ORDER);
        foreach ($m as $hit) {
            $found($hit[0], $digit($hit[2]), $digit($hit[1]));
        }

        return $out;
    }

    /**
     * Las medidas que escribió la persona («una valla de 3x2»), para repetírselas sin que parezcan una promoción. Un «¿tienen
     * 2x1?» no es una medida.
     *
     * @return list<string>
     */
    public static function measures(string $text): array
    {
        $out = [];
        foreach (preg_split('/(?<=[.!?])\s+|\n+/u', $text) ?: [] as $sentence) {
            if (preg_match(self::PROMO_WORDS, $sentence) === 1) {
                continue;
            }
            preg_match_all('/(\b(?:de|medidas?|miden?|tama[ñn]o)\s+(?:unos\s+|aprox\w*\s+)?)?(?<![\p{L}\d.,x×])(\d)\s?(?:[x×]|por)\s?(\d)(?![\d.,]*\d|\s?[x×]\s?\d)(\s?'.self::LENGTH_UNITS.')?/iu', $sentence, $m, PREG_SET_ORDER);
            foreach ($m as $hit) {
                if ($hit[1] !== '' || ($hit[4] ?? '') !== '') {
                    $out[] = $hit[2].'x'.$hit[3].' m';
                }
            }
        }

        return $out;
    }

    /**
     * Lo que dicen los hechos: cifras, porcentajes aparte (un stock de 4 no respalda «4 % de descuento»), promociones y, en
     * `counts`, las cifras que no son una hora ni una fecha: «abrimos a las 9:00» no respalda «te quedan 9 horas» (0.84.0).
     *
     * @param  array<mixed>  $facts
     * @return array{numbers: list<float>, counts: list<float>, percents: list<float>, promos: array<string, true>}
     */
    public static function facts(array $facts): array
    {
        $out = ['numbers' => [], 'counts' => [], 'percents' => [], 'promos' => []];
        self::collect($facts, '', false, $out);
        $unique = fn (array $values): array => array_values(array_unique($values, SORT_REGULAR));

        return ['numbers' => $unique($out['numbers']), 'counts' => $unique($out['counts']), 'percents' => $unique($out['percents']), 'promos' => $out['promos']];
    }

    /**
     * @param  array<mixed>  $facts
     * @param  array{numbers: list<float>, counts: list<float>, percents: list<float>, promos: array<string, true>}  $out
     */
    private static function collect(array $facts, string $key, bool $percent, array &$out): void
    {
        // `{kind: percent, amount: 10}`: el monto de al lado es un porcentaje.
        $percentKind = false;
        foreach (['kind', 'type', 'discount_type', 'unit'] as $k) {
            $percentKind = $percentKind || (is_string($facts[$k] ?? null) && preg_match('/percent|porcentaje|^%$/i', $facts[$k]) === 1);
        }
        foreach ($facts as $k => $v) {
            $name = is_string($k) ? $k : $key;
            $isPercent = preg_match(self::PERCENT_KEY, $name) === 1 || (is_string($k) ? $percentKind && in_array($k, ['amount', 'value'], true) : $percent);
            if (is_array($v)) {
                self::collect($v, $name, $isPercent, $out);
            } elseif (is_int($v) || is_float($v) || (is_string($v) && is_numeric($v))) {
                $out['numbers'][] = $out['counts'][] = abs((float) $v);
                // «15.000» es quince mil escrito a mano y 15 con decimales de la base: valen las dos lecturas.
                if (is_string($v) && preg_match('/^[1-9]\d{0,2}\.\d{3}$/', trim($v)) === 1) {
                    $out['numbers'][] = $out['counts'][] = (float) str_replace('.', '', trim($v));
                }
                if ($isPercent) {
                    $out['percents'][] = abs((float) $v);
                    if (abs((float) $v) <= 1) {
                        $out['percents'][] = abs((float) $v) * 100;
                    }
                }
            } elseif (is_string($v)) {
                $figures = self::figures($v, true);
                foreach ($figures as $f) {
                    array_push($out[$f['percent'] ? 'percents' : 'numbers'], ...$f['values']);
                }
                foreach (preg_match(self::CLOCK, $v) === 1 ? self::figures((string) preg_replace(self::CLOCK, ' ', $v), true) : $figures as $f) {
                    if (! $f['percent']) {
                        array_push($out['counts'], ...$f['values']);
                    }
                }
                foreach (array_keys(self::promos($v, true)) as $promo) {
                    $out['promos'][$promo] = true;
                }
            }
        }
    }

    /**
     * Los montos escritos en letras y el texto sin ellos. Solo cuentan los de mil en adelante, los que llevan la moneda y los
     * porcentajes: «dos camisetas» o «mil gracias» no son un monto.
     *
     * @return array{0: list<array{raw: string, values: list<float>, decimals: int, percent: bool, money: bool, plain: bool}>, 1: string}
     */
    private static function wordAmounts(string $text): array
    {
        static $pattern = null;
        if ($pattern === null) {
            $words = array_map(fn (string $w): string => strtr($w, ['dieciseis' => 'diecis[eé]is', 'veintiun' => 'veinti[uú]n', 'veintidos' => 'veintid[oó]s', 'veintitres' => 'veintitr[eé]s', 'veintiseis' => 'veintis[eé]is']), array_keys(self::WORDS));
            usort($words, fn (string $a, string $b): int => strlen($b) <=> strlen($a));
            $one = '(?:'.implode('|', $words).'|mil|mill[oó]n|millones|medio|media)';
            $pattern = '/(?<![\p{L}\d])'.$one.'(?![\p{L}\d])(?:\s+(?:y\s+)?'.$one.'(?![\p{L}\d]))*/iu';
        }
        $out = [];
        $clean = $text;
        preg_match_all($pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($matches as $m) {
            [$raw, $at] = $m[0];
            $after = substr($text, $at + strlen($raw), 60);
            $value = self::wordValue($raw);
            $percent = preg_match('/^\s+por\s?ciento\b|^\s?%/iu', $after) === 1;
            $currency = preg_match('/^\s+(?:de\s+)?('.self::CURRENCY.')\b/iu', $after, $unit) === 1 ? ' '.$unit[1] : '';
            // «80 mil»: el «mil» es la escala de la cifra que va antes.
            $scales = preg_match('/\d\s?$/', substr($text, max(0, $at - 3), min(3, $at))) === 1;
            if ($value === null || $scales || ! ($percent || $currency !== '' || ($value >= 1000 && preg_match('/^mil$/iu', $raw) !== 1))
                || preg_match('/^\s+(?:de\s+)?(?:gracias|disculpas|perdones|[eé]xitos|bendiciones|abrazos|besos|amores|maneras|formas|veces)\b/iu', $after) === 1
                || ($percent && $value === 100.0 && self::isFigureOfSpeech((string) preg_replace('/^\s+por\s?ciento\b|^\s?%/iu', '', $after)))) {
                continue;
            }
            $value *= mb_strtolower($currency) === ' lucas' ? 1000 : 1;
            $out[] = ['raw' => $raw.($percent ? ' %' : $currency), 'values' => [$value], 'decimals' => 0, 'percent' => $percent, 'money' => ! $percent, 'plain' => false];
            $clean = substr_replace($clean, str_repeat(' ', strlen($raw)), $at, strlen($raw));
        }

        return [$out, $clean];
    }

    /** «Doscientos treinta y nueve mil» → 239000; null si las palabras no forman un número. */
    private static function wordValue(string $raw): ?float
    {
        // «un quince por ciento»: «un» es artículo, no se suma.
        $raw = (string) preg_replace('/^una?\s+(?!mil|medi)/iu', '', $raw);
        $total = 0.0;
        $group = 0.0;
        $last = 0.0;
        $any = false;
        foreach (preg_split('/\s+/u', strtr(mb_strtolower($raw), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u'])) ?: [] as $word) {
            if ($word === 'y') {
                continue;
            }
            if ($word === 'medio' || $word === 'media') {
                // «medio millón» o «dos millones y medio».
                if ($last > 1) {
                    $total += $last / 2;
                } else {
                    $group += 0.5;
                }
            } elseif ($word === 'mil') {
                $total += ($group > 0 ? $group : 1) * 1000;
                [$group, $last] = [0.0, 1000.0];
            } elseif ($word === 'millon' || $word === 'millones') {
                $total = ($total + ($group > 0 ? $group : 1)) * 1_000_000;
                [$group, $last] = [0.0, 1_000_000.0];
            } else {
                $group += self::WORDS[$word] ?? 0;
                $last = 0.0;
            }
            $any = true;
        }

        return $any ? $total + $group : null;
    }

    /** «100 % algodón», «100 % seguro»: una forma de hablar. «100 % de descuento» o «el 100 %.» sí son una cifra. */
    private static function isFigureOfSpeech(string $after): bool
    {
        return preg_match('/^\s+(?!(?:de|del|en|y|o|a|al|off|si|que|por|sobre|gratis|reembols\w+|devoluci\w+)\b)\p{L}/iu', $after) === 1;
    }

    /**
     * ¿Está en los hechos la promoción (`promos`)? «Para tu valla de 3x2» vale con una medida; «promo 3x2», no.
     *
     * @param  array<string, true>  $promos
     */
    public static function backsPromo(array $promos, string $promo): bool
    {
        $key = rtrim($promo, '?');

        return isset($promos[$key]) || ($key !== $promo && isset($promos[$key.'m']));
    }

    private static function inPromoSentence(string $text, string $raw): bool
    {
        foreach (preg_split('/(?<=[.!?])\s+|\n+/u', $text) ?: [] as $sentence) {
            if (str_contains($sentence, trim($raw)) && preg_match(self::PROMO_WORDS, $sentence) === 1) {
                return true;
            }
        }

        return false;
    }

    /** ¿La frase dice que eso no se ofrece? «No manejamos 2x1» no promete nada. */
    private static function refuses(string $text, string $raw): bool
    {
        foreach (preg_split('/(?<=[.!?])\s+|\n+|,\s+(?=pero\b)/u', $text) ?: [] as $sentence) {
            if (str_contains($sentence, trim($raw))
                && preg_match('/\bno\s+(?:(?:lo|la|los|las|te|se|le)\s+)*(?:tenemos|manejamos|hay|contamos|ofrecemos|hacemos|damos|puedo|podemos|aplica\w*|es|est[aá]\w*|vendemos)\b[^,;]*'.preg_quote(trim($raw), '/').'/iu', $sentence) !== 1) {
                return false;
            }
        }

        return true;
    }
}
