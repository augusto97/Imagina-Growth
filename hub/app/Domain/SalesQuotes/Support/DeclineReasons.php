<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Support;

/**
 * Por qué dice que no el cliente (0.92.0, docs/diseno/venta-en-el-chat.md §2.3 y §4): los motivos del negocio, dichos por él. No está «no
 * volvió a contestar», que es del equipo. La clave es la misma que guarda el lead.
 */
final class DeclineReasons
{
    /** @return array<string, string> clave => cómo lo lee el cliente */
    public static function forClient(): array
    {
        return [
            'price' => (string) __('Es más de lo que quiero gastar'),
            'elsewhere' => (string) __('Ya lo conseguí en otro lado'),
            'timing' => (string) __('Ahora no es el momento'),
            'not_offered' => (string) __('No es lo que estoy buscando'),
            'far' => (string) __('Me queda lejos'),
            'other' => (string) __('Otro motivo'),
        ];
    }
}
