<?php

declare(strict_types=1);

namespace App\Domain\Api\Support;

/**
 * Alcances de los tokens de la API pública y del servidor MCP (M19, docs/api-publica.md).
 * Un token solo puede lo que dicen sus alcances; `contacts:pii` es el único que deja ver
 * correos y teléfonos completos. `agent:read` y `agent:write` (0.70.0) son lo que sabe el agente con IA (MCP). Los de los
 * chats, las citas y los cobros (0.80.0) y los de los casos (0.94.0) no los tiene ningún token de antes: hay que marcarlos.
 */
final class Scopes
{
    public const ALL = [
        'contacts:read', 'contacts:write', 'contacts:pii', 'events:write', 'orders:read',
        'segments:read', 'campaigns:write', 'leads:read', 'leads:write', 'webhooks:manage',
        'conversations:read', 'conversations:write', 'appointments:read', 'appointments:write', 'payments:read', 'payments:write',
        'cases:read', 'cases:write',
        'analytics:read', 'agent:read', 'agent:write', 'mcp',
    ];

    /** Lo que se marca por defecto al crear un token (solo lectura sin datos personales). */
    public const DEFAULT = ['contacts:read', 'orders:read', 'segments:read', 'analytics:read'];

    /**
     * @param  array<mixed>  $scopes
     * @return list<string>
     */
    public static function clean(array $scopes): array
    {
        return array_values(array_intersect(self::ALL, array_map('strval', $scopes)));
    }
}
