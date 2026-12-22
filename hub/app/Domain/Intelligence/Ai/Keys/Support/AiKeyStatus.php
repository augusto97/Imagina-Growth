<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Keys\Support;

use App\Domain\Intelligence\Ai\Keys\Jobs\SendAiKeyAlert;
use App\Domain\Intelligence\Ai\Keys\Models\AiProviderKey;
use App\Domain\Intelligence\Ai\Support\AiRouter;
use Illuminate\Database\Eloquent\Builder;

/**
 * El estado de la clave de un negocio según sus últimas llamadas (0.70.0): una falla que no se arregla con volver a
 * intentar (la clave, el saldo, el permiso o el modelo) la deja en `error` con el motivo, para decirlo en Ajustes → IA;
 * cuando vuelve a servir queda `active`. Lo de la plataforma va en `AiHealth`, nunca aquí.
 *
 * Dueños y administradores se enteran (0.77.0, `SendAiKeyAlert`) una vez por problema y otra al resolverse. `alert_state`
 * guarda qué se avisó, `código|modelo`: que otro modelo de la misma clave responda no lo da por resuelto (OpenRouter
 * niega por saldo solo lo caro; un permiso o un modelo retirado fallan solo en ese modelo).
 */
final class AiKeyStatus
{
    /** Lo que es de la cuenta del negocio en su proveedor. */
    public const ACCOUNT_SIDE = ['auth', 'billing', 'permission', 'model'];

    /** Lo que es de un modelo y no de toda la cuenta. */
    public const MODEL_SIDE = ['permission', 'model'];

    /** Sin volver a fallar en este tiempo, cualquier respuesta de la clave da el problema por resuelto. */
    private const QUIET_HOURS = 24;

    public static function failure(string $workspaceId, string $provider, string $code, string $detail, string $model): void
    {
        $key = in_array($code, self::ACCOUNT_SIDE, true) ? self::key($workspaceId, $provider) : null;
        if ($key === null) {
            return;
        }
        $key->forceFill(['status' => 'error', 'last_error' => mb_substr($code.' · '.$detail, 0, 400), 'failed_at' => now()])->save();
        AiRouter::forget($workspaceId);
        $known = self::problem($key->alert_state);
        $state = mb_substr($code.'|'.$model, 0, 191);
        if ($known !== null) {
            $modelSide = in_array($code, self::MODEL_SIDE, true);
            if ($known['code'] === $code || $modelSide) {
                // Ya se avisó de esto (o de algo peor: toda la cuenta). Queda el del agente, que es el que más se nota.
                $primary = app(AiRouter::class)->route($workspaceId);
                $same = in_array($known['code'], self::MODEL_SIDE, true) === $modelSide;
                if ($same && $known['model'] !== $model && ! ($primary !== null && $primary->provider === $provider && $primary->model === $known['model'])) {
                    $key->forceFill(['alert_state' => $state])->save();
                }

                return;
            }
        }
        // Dos mensajes a la vez: solo uno cambia la fila y avisa.
        if (self::unchanged($key)->update(['alert_state' => $state, 'alert_sent_at' => now()]) === 1) {
            SendAiKeyAlert::dispatch($workspaceId, $key->id, $code, $model);
        }
    }

    /** Una llamada salió bien: si la clave estaba con un problema y ya no lo tiene, vuelve a estar bien y se avisa. */
    public static function success(string $workspaceId, string $provider, string $model): void
    {
        $key = self::key($workspaceId, $provider, troubled: true);
        if ($key === null) {
            return;
        }
        $known = self::problem($key->alert_state);
        $solved = $known === null || $known['code'] === 'auth' || $known['model'] === $model
            || $key->failed_at === null || $key->failed_at->lt(now()->subHours(self::QUIET_HOURS));
        if (! $solved) {
            return;
        }
        $changed = self::unchanged($key)->update(['status' => 'active', 'last_error' => null, 'alert_state' => null, 'alert_sent_at' => null, 'updated_at' => now()]);
        AiRouter::forget($workspaceId);
        if ($changed === 1 && $known !== null) {
            SendAiKeyAlert::dispatch($workspaceId, $key->id, null, $model);
        }
    }

    /** ¿El problema de la clave deja sin responder a ese modelo? (el del agente, para `AiAvailability`). */
    public static function stops(string $status, ?string $lastError, ?string $alertState, string $model): bool
    {
        if ($status !== 'error') {
            return false;
        }
        $known = self::problem($alertState);
        $code = $known['code'] ?? trim((string) strtok((string) $lastError, '·'));

        return in_array($code, self::ACCOUNT_SIDE, true) && ($known === null || $code === 'auth' || $known['model'] === $model);
    }

    /** @return array{code: string, model: string}|null */
    public static function problem(?string $alertState): ?array
    {
        if ($alertState === null || $alertState === '') {
            return null;
        }
        [$code, $model] = array_pad(explode('|', $alertState, 2), 2, '');

        return ['code' => $code, 'model' => $model];
    }

    private static function key(string $workspaceId, string $provider, bool $troubled = false): ?AiProviderKey
    {
        return AiProviderKey::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('provider', $provider)
            ->when($troubled, fn ($q) => $q->where(fn ($w) => $w->where('status', 'error')->orWhereNotNull('alert_state')))->first();
    }

    /** @return Builder<AiProviderKey> la fila, si nadie cambió su aviso entretanto */
    private static function unchanged(AiProviderKey $key): Builder
    {
        $query = AiProviderKey::withoutWorkspaceScope()->whereKey($key->id);

        return $key->alert_state === null ? $query->whereNull('alert_state') : $query->where('alert_state', $key->alert_state);
    }
}
