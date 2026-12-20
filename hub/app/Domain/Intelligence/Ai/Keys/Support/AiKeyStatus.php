<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Keys\Support;

use App\Domain\Intelligence\Ai\Keys\Models\AiProviderKey;
use App\Domain\Intelligence\Ai\Support\AiRouter;

/**
 * El estado de la clave de un negocio según sus últimas llamadas (0.70.0): una falla que no se arregla con volver a
 * intentar (la clave, el saldo, el permiso o el modelo) la deja en `error` con el motivo, para decirlo en Ajustes → IA;
 * la siguiente llamada que sale bien la vuelve a `active`. Lo de la plataforma va en `AiHealth`, nunca aquí.
 */
final class AiKeyStatus
{
    /** Lo que es de la cuenta del negocio en su proveedor. */
    public const ACCOUNT_SIDE = ['auth', 'billing', 'permission', 'model'];

    public static function failure(string $workspaceId, string $provider, string $code, string $detail): void
    {
        if (! in_array($code, self::ACCOUNT_SIDE, true)) {
            return;
        }
        AiProviderKey::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('provider', $provider)
            ->update(['status' => 'error', 'last_error' => mb_substr($code.' · '.$detail, 0, 400), 'failed_at' => now(), 'updated_at' => now()]);
        AiRouter::forget($workspaceId);
    }

    /** Una llamada salió bien: si la clave estaba con error, vuelve a estar bien (una consulta que no toca nada si ya lo estaba). */
    public static function success(string $workspaceId, string $provider): void
    {
        AiProviderKey::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('provider', $provider)->where('status', 'error')
            ->update(['status' => 'active', 'last_error' => null, 'updated_at' => now()]);
    }
}
