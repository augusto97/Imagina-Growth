<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Support;

use App\Domain\Services\Leads\Close\LostReasons;

/**
 * Por qué dice que no el cliente (0.92.0, docs/diseno/venta-en-el-chat.md §2.3 y §4): los motivos del negocio, dichos por él. No está «no
 * volvió a contestar», que es del equipo, ni los que el negocio escribió para sí. La clave es la de fábrica de la lista del embudo
 * (`LostReasons`): así, al perder el lead, ya viene marcado el que dijo el cliente.
 */
final class DeclineReasons
{
    /** @return array<string, string> los que se le ofrecen: sin los que el negocio quitó de su lista */
    public static function forClient(string $workspaceId): array
    {
        return array_intersect_key(self::all(), LostReasons::for($workspaceId)->live());
    }

    /** @return array<string, string> clave => cómo lo dice el cliente, también si el negocio ya lo quitó */
    public static function all(): array
    {
        return [
            'price' => (string) __('Es más de lo que quiero gastar'),
            'competitor' => (string) __('Ya lo conseguí en otro lado'),
            'timing' => (string) __('Ahora no es el momento'),
            'not_offered' => (string) __('No es lo que estoy buscando'),
            'too_far' => (string) __('Me queda lejos'),
            'other' => (string) __('Otro motivo'),
        ];
    }
}
