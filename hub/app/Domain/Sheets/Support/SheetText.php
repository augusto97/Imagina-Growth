<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Support;

use Normalizer;

/**
 * Lo que está escrito en una hoja (0.90.0, docs/diseno/conexiones-abiertas.md §2.3), como se lee y como se compara. Una hoja la escribe
 * mucha gente a su manera: «50kg», «50 Kg.», «1.000», «1/2"», «CEMENTO  GRIS».
 *
 * - `cell`: la celda en una línea; la falla de una fórmula («#N/A») es una celda vacía.
 * - `title`: un título para compararlo con otro («  Precio » y «PRECIO» son el mismo).
 * - `lines`: textos en pedazos comparables. La misma función pasa por lo que se busca y por lo que hay en la hoja.
 */
final class SheetText
{
    /** Lo que muestra una celda cuya fórmula falló. */
    private const BROKEN = '/^#(?:N\/A|N\/D|NOMBRE\?|NAME\?|¡?VALOR!|VALUE!|¡?REF!|¡?DIV\/0!|¡?NUM!|NULL!|¡?NULO!|ERROR!|SPILL!|CALC!)$/iu';

    private const CELL_MAX = 500;

    /** Fracciones que vienen en una sola letra: «1½» es uno y medio, no once medios. */
    private const FRACTIONS = '½¼¾⅓⅔⅛⅜⅝⅞';

    /** Cada medida con las formas en que se escribe. Solo cuenta pegada a un número: «metro» solo puede ser un producto. */
    private const UNITS = [
        'mcuad' => '(?:m|mt|mts|mtrs?) ?2|metros? cuadrados?', 'mcub' => '(?:m|mt|mts|mtrs?) ?3|metros? cubicos?', 'cmcuad' => 'cms? ?2|centimetros? cuadrados?',
        'kg' => 'kg|kgs|kgr|kilo|kilos|kilogramos?', 'g' => 'g|gr|grs|gms?|gramos?', 'mg' => 'mg|mgs|miligramos?', 'lb' => 'lb|lbs|libras?', 'oz' => 'oz|onzas?',
        'ml' => 'ml|mls|cc|c c|mililitros?|cm ?3', 'l' => 'l|lt|lts|ltrs?|litros?', 'gal' => 'gal|gals|gl|gln|glns|galon|galones',
        'mm' => 'mm|mms|milimetros?', 'cm' => 'cm|cms|centimetros?', 'km' => 'km|kms|kilometros?', 'm' => 'm|mt|mts|mtrs?|metros?',
        'pulg' => 'pulg|pulgs|pulgadas?|plg|in|inch', 'pie' => 'pies?|ft', 'und' => 'und|unds|un|uni|unid|unids|uds?|u|unidad|unidades|pza|pzas|pz|piezas?',
        'w' => 'w|watts?|vatios?', 'v' => 'v|volts?|voltios?', 'hp' => 'hp', 'a' => 'amp|amps|amperios?', 'min' => 'min|mins|minutos?', 'h' => 'h|hr|hrs|horas?',
    ];

    public static function cell(string $value): string
    {
        $value = trim((string) preg_replace('/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', ' ', mb_scrub($value, 'UTF-8')));

        return preg_match(self::BROKEN, $value) === 1 ? '' : trim(mb_substr($value, 0, self::CELL_MAX));
    }

    public static function title(string $title): string
    {
        return trim((string) preg_replace('/[^a-z0-9%$#+]+/', ' ', self::plain($title)));
    }

    /**
     * Cada texto en pedazos separados por un espacio: palabras (`cemento`; con `~` si venía abreviada: `cem~`), números (`1000`, `2_5`,
     * `1|2`) y números con su medida (`50kg`, `1|2pulg`).
     *
     * @param  list<string>  $texts
     * @return list<string>
     */
    public static function lines(array $texts): array
    {
        if ($texts === []) {
            return [];
        }
        // De una sola pasada: una hoja tiene miles de celdas.
        $all = implode("\n", array_map(fn (string $t): string => strtr($t, ["\n" => ' ', "\r" => ' ', '~' => ' ', '_' => ' ', '|' => ' ']), $texts));
        $all = (string) preg_replace(['/(?<=\d)(?=['.self::FRACTIONS.'])/u', '/\bn(?:[°º]|\.[°º]|ro\.|o\.|ros\.|um\.)(?= ?\d)/iu', '/(?<=[\d'.self::FRACTIONS.']) ?(?:"|\'\'|”|“|″|´´|’’)/u'], [' ', ' numero ', ' pulg '], $all);
        $all = self::plain($all);
        $all = (string) preg_replace_callback('/\d+(?:[.,\/]\d+)*/', fn (array $m): string => self::number($m[0]), $all);
        $all = (string) preg_replace('/\bc ?\/ ?u\b/', ' ', $all);
        // «50kg», «50 kilos» y «50 KG.» son lo mismo.
        $units = [];
        foreach (self::UNITS as $unit => $written) {
            $units['/(?<![a-z])(\d[\d_|]*) ?(?:'.$written.')\b\.?/'] = '$1'.$unit.' ';
        }
        $all = (string) preg_replace(array_keys($units), array_values($units), $all);
        // «AB1234» es la referencia «AB 1234»; una medida se queda pegada a su número.
        $all = (string) preg_replace(['/(?<=[a-z])(?=\d)/', '/(?<=\d)(?!(?:'.implode('|', array_keys(self::UNITS)).') )(?=[a-z])/', '/\b([a-z]{2,})\.(?= |\d|$)/m', '/[^a-z0-9_|~\n]+/', '/ +/'], [' ', ' ', '$1~ ', ' ', ' '], $all);

        return array_map(trim(...), explode("\n", $all));
    }

    /** ¿Es una palabra o un número? Un número va con su medida, si la tiene. */
    public static function isNumber(string $piece): bool
    {
        return $piece !== '' && ctype_digit($piece[0]);
    }

    /** Sin tildes, mayúsculas ni letras raras. Los saltos de línea se quedan. */
    private static function plain(string $text): string
    {
        $text = Normalizer::normalize(mb_strtolower(mb_scrub($text, 'UTF-8')), Normalizer::FORM_KD) ?: $text;
        $text = strtr($text, ["\u{2044}" => '/', "\u{00D7}" => ' x ', "\u{00F8}" => 'o', "\u{00DF}" => 'ss', "\u{2032}" => ' ', "\u{2013}" => '-', "\u{2014}" => '-']);

        return (string) preg_replace('/[^\x00-\x7F]+/', '', $text);
    }

    /** «1.000» son mil, «2,50» son dos y medio, «1/2» es un medio. */
    private static function number(string $n): string
    {
        if (str_contains($n, '/')) {
            return strtr($n, ['/' => '|', '.' => '_', ',' => '_']);
        }
        if (preg_match('/^([1-9]\d{0,2}(?:([.,])\d{3})(?:\2\d{3})*)(?:[.,](\d{1,2}))?$/', $n, $m) === 1) {
            return self::decimal((string) preg_replace('/\D/', '', $m[1]), $m[3] ?? '');
        }
        if (preg_match('/^(\d+)[.,](\d+)$/', $n, $m) === 1) {
            return self::decimal($m[1], $m[2]);
        }

        return trim(strtr($n, ['.' => ' ', ',' => ' ']));
    }

    private static function decimal(string $whole, string $part): string
    {
        $part = rtrim($part, '0');

        return $part === '' ? $whole : $whole.'_'.$part;
    }
}
