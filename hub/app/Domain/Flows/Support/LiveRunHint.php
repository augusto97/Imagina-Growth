<?php

declare(strict_types=1);

namespace App\Domain\Flows\Support;

use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * «Esta persona ya va por este flujo» (0.42.0, rendimiento): una pista en la caché (`ws:{id}:flowlive:{flujo}:{contacto}`, con
 * la cita, el pedido o el envío al final si el recorrido es por eso: `RunSubject`, 0.84.0)
 * para que `RouteFlowTriggers` no encole un `EnterFlowJob` por cada vista de producto mientras la persona tiene un run
 * vivo en ese flujo (abandono de navegación: decenas de `product.viewed` durante la espera). `EnterFlow` la deja al crear
 * el run y cuando lo niega porque ya hay uno vivo; `FinishRun` la borra al cerrar el run. Solo es una pista: la regla
 * sigue en `EnterFlow` (nunca dos runs vivos) y la pista vence a los `TTL_SECONDS` por si un run cerró por otro camino;
 * después de eso pasa un job, que la vuelve a dejar si el run sigue vivo. Sin caché, todo pasa como antes.
 */
final class LiveRunHint
{
    public const TTL_SECONDS = 600;

    public static function has(string $workspaceId, string $flowId, string $contactId, ?RunSubject $subject = null): bool
    {
        try {
            return Cache::has(self::key($workspaceId, $flowId, $contactId, $subject));
        } catch (Throwable) {
            return false;
        }
    }

    public static function mark(string $workspaceId, string $flowId, string $contactId, ?RunSubject $subject = null): void
    {
        try {
            Cache::put(self::key($workspaceId, $flowId, $contactId, $subject), 1, self::TTL_SECONDS);
        } catch (Throwable) {
            // Sin la pista, el router encola como antes.
        }
    }

    public static function forget(string $workspaceId, string $flowId, string $contactId, ?RunSubject $subject = null): void
    {
        try {
            Cache::forget(self::key($workspaceId, $flowId, $contactId, $subject));
        } catch (Throwable) {
            // Vence sola a los TTL_SECONDS.
        }
    }

    private static function key(string $workspaceId, string $flowId, string $contactId, ?RunSubject $subject): string
    {
        return RedisKey::for($workspaceId, 'flowlive:'.$flowId.':'.$contactId.($subject !== null ? ':'.$subject->key() : ''));
    }
}
