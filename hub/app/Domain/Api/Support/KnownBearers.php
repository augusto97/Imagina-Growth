<?php

declare(strict_types=1);

namespace App\Domain\Api\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Los tokens que ya sirvieron hace poco en la API pública o el MCP (0.67.0, auditoría de seguridad A14). El tope de
 * respuestas 401 por red (`SecurityAuthServiceProvider::API_UNAUTHENTICATED`) frena a quien prueba tokens malos antes de
 * buscarlos, pero una integración que funciona y comparte la IP (CGNAT, una oficina, los servidores de Claude) no debe
 * quedarse afuera por un vecino: su token, ya visto, pasa sin contar. Solo se guarda un HMAC del token, nunca el token.
 * Un token que nunca se usó y llega justo mientras su red está sobre el tope espera el minuto, como los demás.
 */
final class KnownBearers
{
    /**
     * Horas que un token visto pasa sin el tope. Cada uso lo renueva: una integración que trabaja nunca vuelve a contar,
     * aunque un vecino de su red pruebe tokens malos todo el día.
     */
    public const HOURS = 24;

    public static function seen(?string $bearer): bool
    {
        return $bearer !== null && $bearer !== '' && strlen($bearer) <= 4096 && Cache::has(self::key($bearer));
    }

    public static function remember(?string $bearer): void
    {
        if ($bearer !== null && $bearer !== '' && strlen($bearer) <= 4096) {
            Cache::put(self::key($bearer), 1, now()->addHours(self::HOURS));
        }
    }

    private static function key(string $bearer): string
    {
        return 'igr:api-known:'.substr(hash_hmac('sha256', $bearer, hash_hmac('sha256', 'igr-api-known', (string) config('app.key'))), 0, 40);
    }
}
