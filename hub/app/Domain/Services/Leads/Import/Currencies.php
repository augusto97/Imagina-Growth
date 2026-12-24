<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

/** La moneda de un valor de otro programa: por su código, por su nombre («Peso colombiano», «US Dollar») o por su signo. */
final class Currencies
{
    private const NAMES = [
        'COP' => '/colombian|^col$/', 'MXN' => '/mexican|^mex$|^mn$|^m n$/', 'USD' => '/^us$|dolar|dollar|^usd/', 'EUR' => '/euro/', 'VES' => '/bolivar(es)?$|venezolan|^bs/', 'BRL' => '/^r$|real|reais|brazil|brasil/',
        'ARS' => '/argentin/', 'CLP' => '/chilen|chilean/', 'PEN' => '/^s$|^sol(es)?$|peruvian|peruan/', 'UYU' => '/uruguay/', 'PYG' => '/guarani/', 'BOB' => '/bolivian/', 'DOP' => '/dominican/', 'GTQ' => '/quetzal/', 'CRC' => '/colon(es)?$|costa ric/',
        'HNL' => '/lempira/', 'NIO' => '/cordoba/', 'PAB' => '/balboa/', 'CAD' => '/canad/', 'GBP' => '/^libras?|pound|sterling/',
    ];

    private const SIGNS = ['€' => 'EUR', '₡' => 'CRC', '₲' => 'PYG'];

    /** ¿Dice cuál es? «$», «pesos» o «moneda local» no dicen de qué país: es la que se elige para todo el archivo. */
    public static function says(string $text): bool
    {
        return preg_match('/[\p{L}€₡₲]/u', $text) === 1 && preg_match('/^(pesos?|(moneda )?(local|nacional)|n a|ninguna|none)$/', Words::key($text)) !== 1;
    }

    /** El código de la moneda que dice una columna; null si no se reconoce. */
    public static function code(string $text): ?string
    {
        if (preg_match('/\b([A-Z]{3})\b/', trim($text), $m) === 1 && isset(self::NAMES[$m[1]])) {
            return $m[1];
        }
        $key = Words::key($text);
        if (isset(self::NAMES[strtoupper($key)])) {
            return strtoupper($key);
        }
        foreach (self::SIGNS as $sign => $code) {
            if (str_contains($text, $sign)) {
                return $code;
            }
        }
        // «Peso mexicano» y «US Dollar canadiense»: primero lo que dice el país.
        foreach (['CAD', ...array_keys(self::NAMES)] as $code) {
            if (preg_match(self::NAMES[$code], $key) === 1 || ($code === 'COP' && preg_match('/pesos? colomb/', $key) === 1)) {
                return $code;
            }
        }

        return null;
    }

    /** La moneda escrita junto a un valor o en su título («US$ 99.90», «1.250 EUR», «Bs. 38.453», «Precio en dólares»); null si solo trae «$» o nada. */
    public static function beside(string $text): ?string
    {
        foreach (self::SIGNS as $sign => $code) {
            if (str_contains($text, $sign)) {
                return $code;
            }
        }
        if (preg_match_all('/(?<!\p{L})([A-Z]{3})(?!\p{L})/u', strtoupper($text), $m) > 0 && ($codes = array_intersect($m[1], array_keys(self::NAMES))) !== []) {
            return reset($codes);
        }

        return match (true) {
            preg_match('/US\s?\$|U\$S|U\$D|d[oó]lar/iu', $text) === 1 => 'USD',
            preg_match('/(?<!\p{L})(bs\.?s?\.?f?(?!\p{L})|bol[ií]vares)/iu', $text) === 1 => 'VES',
            preg_match('/R\$|(?<!\p{L})reais/iu', $text) === 1 => 'BRL',
            preg_match('/(?<!\p{L})(S\/|soles(?!\p{L}))/iu', $text) === 1 => 'PEN',
            preg_match('/(?<!\p{L})MX\s?\$/i', $text) === 1 => 'MXN',
            preg_match('/(?<!\p{L})COL?\s?\$/i', $text) === 1 => 'COP',
            default => null,
        };
    }
}
