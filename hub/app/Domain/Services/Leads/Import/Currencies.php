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
        if (str_contains($text, '€')) {
            return 'EUR';
        }
        // «Peso mexicano» y «US Dollar canadiense»: primero lo que dice el país.
        foreach (['CAD', ...array_keys(self::NAMES)] as $code) {
            if (preg_match(self::NAMES[$code], $key) === 1 || ($code === 'COP' && preg_match('/pesos? colomb/', $key) === 1)) {
                return $code;
            }
        }

        return null;
    }

    /** La moneda escrita junto a un valor («US$ 99.90», «1.250 EUR»); null si solo trae «$» o nada. */
    public static function beside(string $amount): ?string
    {
        if (preg_match('/\b([A-Z]{3})\b/', strtoupper($amount), $m) === 1 && isset(self::NAMES[$m[1]])) {
            return $m[1];
        }

        return match (true) {
            str_contains($amount, '€') => 'EUR',
            preg_match('/\bU\$?S\s?\$|US\$|U\$D/i', $amount) === 1 => 'USD',
            preg_match('/R\$/', $amount) === 1 => 'BRL',
            default => null,
        };
    }
}
