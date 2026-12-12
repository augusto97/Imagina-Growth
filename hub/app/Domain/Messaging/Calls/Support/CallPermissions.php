<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Support;

use App\Domain\Messaging\Calls\Models\Call;
use App\Domain\Messaging\Calls\Models\CallPermission;
use App\Domain\Messaging\Calls\Models\CallPermissionRequest;
use App\Domain\Messaging\Models\ChannelAccount;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * **La** regla del permiso para llamar por WhatsApp (0.36.0, docs/diseno/llamadas-whatsapp.md §3.2), con las reglas de
 * Meta (`igr-messaging.meta.calls.permission`):
 *
 * - `valid()`: concedido y, si es temporal, sin vencer (7 días desde que lo dio). El negocio solo llama con permiso
 *   vigente, aunque Meta deje llamar sin permiso a algunos números de Colombia y México por la calidad del número: el hub
 *   es más estricto.
 * - `grant()`: el temporal de quien acaba de llamar (`callback`), el que aceptó «¿Te podemos llamar?» (`request`) o el
 *   que dio desde el perfil del negocio (`profile`). Un permanente vigente no baja a temporal.
 * - `end()`: lo negó (`customer`), se quitó por 4 llamadas seguidas sin contestar (`unanswered`) o Meta dice que no hay
 *   (`meta`, el error 138006 al llamar).
 * - `afterOutbound()`: una llamada del negocio contestada deja la racha en 0; una sin contestar o rechazada la sube y, al
 *   llegar a `unanswered_revoke` (4), el permiso se quita (Meta también lo quita y avisa por el webhook).
 * - `connectedToday()`: las llamadas del negocio conectadas del número en las últimas 24 h (tope de 100).
 * - `requestLimit()`: 1 pedido cada 24 h y 2 cada 7 días por persona; una llamada conectada (de cualquiera de los dos)
 *   reinicia la cuenta.
 *
 * Sin datos personales: solo IDs, fechas y la racha.
 */
final class CallPermissions
{
    public static function of(string $accountId, string $contactId): ?CallPermission
    {
        return CallPermission::query()->where('channel_account_id', $accountId)->where('contact_id', $contactId)->first();
    }

    public static function valid(?CallPermission $permission, ?CarbonInterface $at = null): bool
    {
        if ($permission === null || $permission->status !== CallPermission::GRANTED) {
            return false;
        }
        if ($permission->kind === CallPermission::PERMANENT) {
            return true;
        }

        return $permission->expires_at !== null && $permission->expires_at->greaterThan($at ?? now());
    }

    /**
     * Lo que ve la bandeja: `none`, `temporary`, `permanent`, `expired` o `denied`.
     *
     * @return array{status: string, source: string|null, expires_at: string|null, unanswered_streak: int, ended_reason: string|null}
     */
    public static function state(?CallPermission $permission, ?CarbonInterface $at = null): array
    {
        $status = match (true) {
            $permission === null => 'none',
            self::valid($permission, $at) => (string) $permission->kind,
            $permission->status === CallPermission::GRANTED => 'expired',
            $permission->status === CallPermission::DENIED => 'denied',
            default => 'none',
        };

        return [
            'status' => $status,
            'source' => $permission?->source,
            'expires_at' => $status === CallPermission::TEMPORARY ? $permission?->expires_at?->toIso8601String() : null,
            'unanswered_streak' => (int) ($permission->unanswered_streak ?? 0),
            'ended_reason' => in_array($status, ['none', 'denied'], true) ? $permission?->ended_reason : null,
        ];
    }

    public static function grant(ChannelAccount $account, string $contactId, string $kind, string $source, ?CarbonInterface $expiresAt = null, ?CarbonInterface $at = null): CallPermission
    {
        $at = CarbonImmutable::instance($at ?? now());
        $kind = $kind === CallPermission::PERMANENT ? CallPermission::PERMANENT : CallPermission::TEMPORARY;
        $source = in_array($source, CallPermission::SOURCES, true) ? $source : 'request';
        $current = self::of($account->id, $contactId);
        if ($current !== null && $kind === CallPermission::TEMPORARY && $current->kind === CallPermission::PERMANENT && self::valid($current, $at)) {
            return $current; // un permanente vigente no baja a temporal
        }
        $values = [
            'workspace_id' => $account->workspace_id,
            'status' => CallPermission::GRANTED, 'kind' => $kind, 'source' => $source, 'granted_at' => $at,
            'expires_at' => $kind === CallPermission::TEMPORARY ? ($expiresAt !== null ? CarbonImmutable::instance($expiresAt) : $at->addDays(self::rule('temporary_days', 7))) : null,
            'unanswered_streak' => 0, 'ended_reason' => null,
        ];

        return self::save($account, $contactId, $values);
    }

    /** Ya no hay permiso: `denied` si la persona lo negó, `none` si se quitó solo (racha) o Meta dice que no hay. */
    public static function end(ChannelAccount $account, string $contactId, string $reason): CallPermission
    {
        return self::save($account, $contactId, [
            'workspace_id' => $account->workspace_id,
            'status' => $reason === 'customer' ? CallPermission::DENIED : CallPermission::NONE,
            'ended_reason' => in_array($reason, ['customer', 'unanswered', 'meta'], true) ? $reason : 'meta',
            'expires_at' => null,
        ]);
    }

    /** La racha de llamadas del negocio sin contestar, después de que una termina. Devuelve true si el permiso se quitó. */
    public static function afterOutbound(Call $call): bool
    {
        if (! $call->isOutbound() || $call->contact_id === null || ! $call->isEnded()) {
            return false;
        }
        $permission = self::of($call->channel_account_id, $call->contact_id);
        if ($permission === null) {
            return false;
        }
        if ($call->answered_at !== null) {
            $permission->forceFill(['unanswered_streak' => 0])->save();

            return false;
        }
        if (! in_array($call->status, [Call::MISSED, Call::REJECTED], true)) {
            return false; // una falla técnica no cuenta como «no contestó»
        }
        $streak = (int) $permission->unanswered_streak + 1;
        $permission->forceFill(['unanswered_streak' => $streak])->save();
        if ($streak >= self::rule('unanswered_revoke', 4) && $permission->status === CallPermission::GRANTED) {
            $permission->forceFill(['status' => CallPermission::NONE, 'ended_reason' => 'unanswered', 'expires_at' => null])->save();

            return true;
        }

        return false;
    }

    /** Llamadas del negocio conectadas (contestadas) desde ese número en las últimas 24 h. */
    public static function connectedToday(string $accountId, ?CarbonInterface $at = null): int
    {
        $at = CarbonImmutable::instance($at ?? now());

        return Call::query()->where('channel_account_id', $accountId)->where('direction', 'out')
            ->whereNotNull('answered_at')->where('answered_at', '>', $at->subDay())->count();
    }

    public static function connectedPerDay(): int
    {
        return self::rule('connected_per_day', 100);
    }

    /**
     * Si ahora no se puede pedir el permiso: `daily` (ya hubo uno en 24 h) o `weekly` (ya hubo dos en 7 días), con la hora
     * en que se libera. null si se puede.
     *
     * @return array{reason: string, until: CarbonImmutable}|null
     */
    public static function requestLimit(string $accountId, string $contactId, ?CarbonInterface $at = null): ?array
    {
        $at = CarbonImmutable::instance($at ?? now());
        $connected = Call::query()->where('channel_account_id', $accountId)->where('contact_id', $contactId)
            ->whereNotNull('answered_at')->max('answered_at');
        $reset = $connected !== null ? CarbonImmutable::parse((string) $connected, 'UTC') : null;
        $weekStart = $at->subDays(7);
        $since = $reset !== null && $reset->greaterThan($weekStart) ? $reset : $weekStart;
        $sent = CallPermissionRequest::query()->where('channel_account_id', $accountId)->where('contact_id', $contactId)
            ->where('sent_at', '>', $since)->orderBy('sent_at')->pluck('sent_at')
            ->map(fn ($v) => CarbonImmutable::instance($v))->values()->all();
        $dayStart = $at->subDay();
        $today = array_values(array_filter($sent, fn (CarbonImmutable $t) => $t->greaterThan($dayStart)));
        $perDay = self::rule('requests_per_day', 1);
        if (count($today) >= $perDay) {
            return ['reason' => 'daily', 'until' => $today[count($today) - $perDay]->addDay()];
        }
        $perWeek = self::rule('requests_per_week', 2);
        if (count($sent) >= $perWeek) {
            return ['reason' => 'weekly', 'until' => $sent[count($sent) - $perWeek]->addDays(7)];
        }

        return null;
    }

    /** @param  array<string, mixed>  $values */
    private static function save(ChannelAccount $account, string $contactId, array $values): CallPermission
    {
        try {
            return CallPermission::query()->updateOrCreate(['channel_account_id' => $account->id, 'contact_id' => $contactId], $values);
        } catch (UniqueConstraintViolationException) {
            // Dos webhooks a la vez: el segundo actualiza la fila que creó el primero.
            return CallPermission::query()->updateOrCreate(['channel_account_id' => $account->id, 'contact_id' => $contactId], $values);
        }
    }

    private static function rule(string $key, int $default): int
    {
        return max(1, (int) config('igr-messaging.meta.calls.permission.'.$key, $default));
    }
}
